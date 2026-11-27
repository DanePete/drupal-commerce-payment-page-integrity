<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Alert;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Event\AlertRaisedEvent;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Raises, deduplicates, notifies and records responses to alerts.
 *
 * PCI DSS 11.6.1 asks for a mechanism that alerts personnel, and 12.10.5 for
 * a documented response to those alerts, so each alert is stored with its
 * response (who, when, and a note) as well as being logged and emailed. An
 * open alert absorbs repeats of the same finding instead of creating new
 * ones, and email is rate-limited so an attack or a misconfiguration cannot
 * flood the recipients; what the limit holds back goes out in the cron
 * digest.
 */
class AlertManager {

  /**
   * The cache tag for alert listings.
   */
  public const string CACHE_TAG = 'commerce_payment_page_integrity:alerts';

  /**
   * The flood event that counts alert emails.
   */
  private const string MAIL_FLOOD_EVENT = 'commerce_payment_page_integrity.alert_mail';

  /**
   * Constructs an AlertManager.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Mail\MailManagerInterface $mailManager
   *   The mail manager.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   The flood service, used to rate-limit email.
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   The event dispatcher.
   */
  public function __construct(
    protected Connection $database,
    protected ConfigFactoryInterface $configFactory,
    protected MailManagerInterface $mailManager,
    #[Autowire(service: 'logger.channel.commerce_payment_page_integrity')]
    protected LoggerInterface $logger,
    protected TimeInterface $time,
    protected EventLog $eventLog,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected LanguageManagerInterface $languageManager,
    protected FloodInterface $flood,
    protected EventDispatcherInterface $eventDispatcher,
  ) {}

  /**
   * Raises an alert, or counts a repeat of an open one.
   *
   * @param string $type
   *   The alert type, for example "unauthorized_script".
   * @param string $subject
   *   What the alert is about, combined with the type to deduplicate: an open
   *   alert with the same type and subject absorbs this one.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertSeverity $severity
   *   The severity.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $summary
   *   A one-line summary: stored as English text and shown translated, see
   *   StoredMessage. A plain string is shown as it is.
   * @param array<string, mixed> $details
   *   Structured details, stored as JSON. Must not contain personal data.
   * @param string|null $page_id
   *   The payment page concerned, if any.
   * @param int|null $script_id
   *   The inventory item concerned, if any.
   *
   * @return int
   *   The alert ID, new or existing.
   */
  public function raise(string $type, string $subject, AlertSeverity $severity, TranslatableMarkup|string $summary, array $details = [], ?string $page_id = NULL, ?int $script_id = NULL): int {
    $message = $summary;
    $summary = StoredMessage::english($message);
    $now = $this->time->getCurrentTime();
    $dedupe_key = hash('sha256', $type . "\0" . $subject);
    $existing = Query::run($this->database->select('cppi_alert', 'a')
      ->fields('a', ['id', 'severity'])
      ->condition('a.dedupe_key', $dedupe_key)
      ->condition('a.status', 'resolved', '<>')
      ->range(0, 1)
      )
      ->fetchAssoc();

    if ($existing) {
      // The condition is back, if it had cleared.
      $update = $this->database->update('cppi_alert')
        ->expression('occurrences', '[occurrences] + 1')
        ->fields(['updated' => $now, 'cleared_at' => 0])
        ->condition('id', $existing['id']);
      // A repeat can only raise the severity of an open alert.
      if ($severity->rank() > AlertSeverity::from($existing['severity'])->rank()) {
        $update->fields(['updated' => $now, 'cleared_at' => 0, 'severity' => $severity->value]);
      }
      $update->execute();
      $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
      return (int) $existing['id'];
    }

    $id = (int) $this->database->insert('cppi_alert')
      ->fields([
        'created' => $now,
        'updated' => $now,
        'type' => substr($type, 0, 32),
        'dedupe_key' => $dedupe_key,
        'severity' => $severity->value,
        'status' => 'open',
        'summary' => mb_substr($summary, 0, 1024),
        'summary_template' => StoredMessage::encode($message),
        'details' => Json::encode($details),
        'page_id' => $page_id,
        'script_id' => $script_id,
        'occurrences' => 1,
        'notified' => 0,
        'responded_by' => 0,
        'responded_at' => 0,
        'response_note' => '',
      ])
      ->execute();

    $this->logger->log($severity->logLevel(), 'Payment page integrity alert @id (@severity): @summary', [
      '@id' => $id,
      '@severity' => $severity->value,
      '@summary' => $summary,
    ]);
    $this->eventLog->log('alert_raised', $message, [
      'alert_id' => $id,
      'page_id' => $page_id,
      'script_id' => $script_id,
      'data' => ['type' => $type, 'severity' => $severity->value],
    ]);

    // A critical alert means protection or monitoring stopped working, and
    // only this module raises one; it never waits behind the hourly budget
    // that bulk warnings, which outsiders can provoke, use up.
    if ($this->shouldEmail($severity) && ($severity === AlertSeverity::Critical || $this->claimMailSlot())) {
      if ($this->send('alert', ['alerts' => [$this->load($id)]])) {
        $this->database->update('cppi_alert')->fields(['notified' => 1])->condition('id', $id)->execute();
      }
    }
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    $this->eventDispatcher->dispatch(new AlertRaisedEvent($id, $type, $severity, $summary, $details, $page_id, $script_id), AlertRaisedEvent::NAME);
    return $id;
  }

  /**
   * Notes that the condition behind open alerts has cleared.
   *
   * The system never resolves an alert on its own: a skimmer that is present
   * for a few hours and then removed must still leave an alert that a person
   * looks into. The alert is marked "condition cleared" and stays open, or
   * acknowledged, until someone resolves it with a note. Only when a person's
   * own action is what cleared it (authorizing a script, for example) is it
   * resolved, in that person's name.
   *
   * @param string $type
   *   The alert type.
   * @param string $subject
   *   The subject passed to raise().
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $note
   *   What cleared it.
   * @param \Drupal\Core\Session\AccountInterface|null $by
   *   The person whose action cleared it, if any.
   *
   * @return int
   *   The number of alerts concerned.
   */
  public function resolveOpen(string $type, string $subject, TranslatableMarkup|string $note, ?AccountInterface $by = NULL): int {
    $ids = Query::run($this->database->select('cppi_alert', 'a')
      ->fields('a', ['id', 'cleared_at'])
      ->condition('a.dedupe_key', hash('sha256', $type . "\0" . $subject))
      ->condition('a.status', 'resolved', '<>')
      )
      ->fetchAllKeyed();
    foreach ($ids as $id => $cleared_at) {
      if ($by !== NULL) {
        $this->setStatus((int) $id, 'resolved', $note, (int) $by->id(), (string) $by->getAccountName());
        continue;
      }
      if ((int) $cleared_at > 0) {
        continue;
      }
      $alert = $this->load((int) $id);
      $this->database->update('cppi_alert')
        ->fields([
          'cleared_at' => $this->time->getCurrentTime(),
          'cleared_note' => mb_substr(StoredMessage::english($note), 0, 1024),
          'cleared_note_template' => StoredMessage::encode($note),
        ])
        ->condition('id', (int) $id)
        ->execute();
      $this->eventLog->log('alert_cleared', $note, [
        'alert_id' => (int) $id,
        'page_id' => $alert['page_id'] ?? NULL,
        'script_id' => isset($alert['script_id']) ? (int) $alert['script_id'] : NULL,
      ]);
    }
    if ($ids) {
      $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    }
    return count($ids);
  }

  /**
   * Records a person's response to an alert.
   *
   * @param int $id
   *   The alert ID.
   * @param string $status
   *   Either "acknowledged" or "resolved".
   * @param string $note
   *   What was found or done.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The responder.
   */
  public function respond(int $id, string $status, string $note, AccountInterface $account): void {
    if (!in_array($status, ['acknowledged', 'resolved'], TRUE)) {
      throw new \InvalidArgumentException('Unknown alert status.');
    }
    $this->setStatus($id, $status, $note, (int) $account->id(), (string) $account->getAccountName());
  }

  /**
   * Loads one alert.
   *
   * @param int $id
   *   The alert ID.
   *
   * @return array<string, mixed>|null
   *   The row with details decoded, or NULL.
   */
  public function load(int $id): ?array {
    $row = Query::run($this->database->select('cppi_alert', 'a')
      ->fields('a')
      ->condition('a.id', $id)
      )
      ->fetchAssoc();
    if (!$row) {
      return NULL;
    }
    $row['details'] = Json::decode((string) $row['details']) ?: [];
    return $row;
  }

  /**
   * Loads alerts, newest activity first.
   *
   * @param array{status?: string, severity?: string, type?: string, page_id?: string} $filters
   *   Optional filters; status "unresolved" means open or acknowledged.
   * @param int|null $limit
   *   Page size for a pager, or NULL for every matching row.
   * @param bool $mostSevereFirst
   *   Whether to put critical alerts before warnings and warnings before
   *   notices, newest first within each, so that a critical alert is never
   *   on a later page behind routine ones.
   *
   * @return list<array<string, mixed>>
   *   Rows with details decoded.
   */
  public function list(array $filters = [], ?int $limit = 50, bool $mostSevereFirst = FALSE): array {
    $query = $this->database->select('cppi_alert', 'a')->fields('a');
    if ($limit !== NULL) {
      $pager = $query->extend(PagerSelectExtender::class);
      assert($pager instanceof PagerSelectExtender);
      $query = $pager->limit($limit);
    }
    if (($filters['status'] ?? '') === 'unresolved') {
      $query->condition('a.status', 'resolved', '<>');
    }
    elseif (!empty($filters['status'])) {
      $query->condition('a.status', $filters['status']);
    }
    foreach (['severity', 'type', 'page_id'] as $field) {
      if (!empty($filters[$field])) {
        $query->condition('a.' . $field, $filters[$field]);
      }
    }
    if ($mostSevereFirst) {
      $query->addExpression("CASE [a].[severity] WHEN 'critical' THEN 3 WHEN 'warning' THEN 2 ELSE 1 END", 'severity_rank');
      $query->orderBy('severity_rank', 'DESC');
    }
    $query->orderBy('a.updated', 'DESC')->orderBy('a.id', 'DESC');
    $rows = [];
    foreach (Query::run($query)->fetchAll(FetchAs::Associative) as $row) {
      $row['details'] = Json::decode((string) $row['details']) ?: [];
      $rows[] = $row;
    }
    return $rows;
  }

  /**
   * Counts unresolved alerts per severity.
   *
   * @return array<string, int>
   *   Counts keyed by severity value, every severity present.
   */
  public function countUnresolved(): array {
    $counts = array_fill_keys(array_map(static fn (AlertSeverity $severity): string => $severity->value, AlertSeverity::cases()), 0);
    $query = $this->database->select('cppi_alert', 'a');
    $query->addField('a', 'severity');
    $query->addExpression('COUNT(*)', 'total');
    $query->condition('a.status', 'resolved', '<>');
    $query->groupBy('a.severity');
    foreach (Query::run($query)->fetchAllKeyed() as $severity => $total) {
      $counts[$severity] = (int) $total;
    }
    return $counts;
  }

  /**
   * Emails, in one message, alerts that the rate limit held back.
   *
   * @return int
   *   The number of alerts included.
   */
  public function sendDigest(): int {
    $severities = array_values(array_filter(AlertSeverity::cases(), fn (AlertSeverity $severity): bool => $this->shouldEmail($severity)));
    if (!$severities) {
      return 0;
    }
    // Most severe first, then oldest: a flood of warnings must not push a
    // more severe alert to a later digest.
    $query = $this->database->select('cppi_alert', 'a')
      ->fields('a')
      ->condition('a.notified', 0)
      ->condition('a.status', 'resolved', '<>')
      ->condition('a.severity', array_map(static fn (AlertSeverity $severity): string => $severity->value, $severities), 'IN')
      ->range(0, 100);
    $query->addExpression("CASE [a].[severity] WHEN 'critical' THEN 3 WHEN 'warning' THEN 2 ELSE 1 END", 'severity_rank');
    $query->orderBy('severity_rank', 'DESC')->orderBy('a.id');
    $rows = Query::run($query)->fetchAll(FetchAs::Associative);
    if (!$rows) {
      return 0;
    }
    foreach ($rows as &$row) {
      $row['details'] = Json::decode((string) $row['details']) ?: [];
    }
    unset($row);
    $waiting = (int) Query::run($this->database->select('cppi_alert', 'a')
      ->condition('a.notified', 0)
      ->condition('a.status', 'resolved', '<>')
      ->condition('a.severity', array_map(static fn (AlertSeverity $severity): string => $severity->value, $severities), 'IN')
      ->countQuery()
      )
      ->fetchField();
    if ($this->send('digest', ['alerts' => $rows, 'remaining' => max(0, $waiting - count($rows))])) {
      $this->database->update('cppi_alert')
        ->fields(['notified' => 1])
        ->condition('id', array_column($rows, 'id'), 'IN')
        ->execute();
      return count($rows);
    }
    return 0;
  }

  /**
   * Deletes resolved alerts last updated before a timestamp.
   *
   * @param int $before
   *   The cutoff.
   *
   * @return int
   *   The number of alerts deleted.
   */
  public function purge(int $before): int {
    $deleted = (int) $this->database->delete('cppi_alert')
      ->condition('status', 'resolved')
      ->condition('updated', $before, '<')
      ->execute();
    if ($deleted) {
      $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    }
    return $deleted;
  }

  /**
   * Returns the addresses alerts go to.
   *
   * Falls back to the site email address, so that a fresh install still
   * alerts someone.
   *
   * @return list<string>
   *   The addresses.
   */
  public function recipients(): array {
    $emails = array_values(array_filter((array) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('alerts.emails')));
    if (!$emails) {
      $site_mail = (string) $this->configFactory->get('system.site')->get('mail');
      $emails = $site_mail !== '' ? [$site_mail] : [];
    }
    return $emails;
  }

  /**
   * Sets an alert's status and records the response.
   *
   * @param int $id
   *   The alert ID.
   * @param string $status
   *   The new status.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $note
   *   What was found or done: a person's words, or a translatable system note.
   * @param int $uid
   *   The responder, 0 for the system.
   * @param string $name
   *   The responder's account name at the time, for the history.
   */
  protected function setStatus(int $id, string $status, TranslatableMarkup|string $note, int $uid, string $name = ''): void {
    $alert = $this->load($id);
    if (!$alert) {
      throw new \InvalidArgumentException('Unknown alert.');
    }
    $now = $this->time->getCurrentTime();
    $this->database->update('cppi_alert')
      ->fields([
        'status' => $status,
        'updated' => $now,
        'responded_by' => $uid,
        'responded_at' => $now,
        'response_note' => mb_substr(StoredMessage::english($note), 0, 4000),
        'response_note_template' => StoredMessage::encode($note),
      ])
      ->condition('id', $id)
      ->execute();
    $this->eventLog->log('alert_' . $status, $note !== '' ? $note : StoredMessage::parts($alert['summary_template'] ?? NULL, (string) $alert['summary']), [
      'alert_id' => $id,
      'page_id' => $alert['page_id'],
      'script_id' => $alert['script_id'] !== NULL ? (int) $alert['script_id'] : NULL,
      'uid' => $uid,
      'data' => ['previous_status' => $alert['status'], 'account_name' => $name],
    ]);
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
  }

  /**
   * Whether alerts of a severity are emailed at all.
   *
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertSeverity $severity
   *   The severity.
   */
  protected function shouldEmail(AlertSeverity $severity): bool {
    $minimum = AlertSeverity::tryFrom((string) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('alerts.email_min_severity')) ?? AlertSeverity::Warning;
    return $severity->rank() >= $minimum->rank();
  }

  /**
   * Takes one slot of the hourly email budget, if one is free.
   */
  protected function claimMailSlot(): bool {
    $limit = max(1, (int) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('alerts.email_hourly_limit'));
    if (!$this->flood->isAllowed(self::MAIL_FLOOD_EVENT, $limit, 3600, 'site')) {
      return FALSE;
    }
    $this->flood->register(self::MAIL_FLOOD_EVENT, 3600, 'site');
    return TRUE;
  }

  /**
   * Sends an alert or digest message.
   *
   * @param string $key
   *   Either "alert" or "digest".
   * @param array<string, mixed> $params
   *   The message parameters.
   */
  protected function send(string $key, array $params): bool {
    $recipients = $this->recipients();
    if (!$recipients) {
      return FALSE;
    }
    $result = $this->mailManager->mail(
      'commerce_payment_page_integrity',
      $key,
      implode(', ', $recipients),
      $this->languageManager->getDefaultLanguage()->getId(),
      $params,
    );
    return !empty($result['result']);
  }

}
