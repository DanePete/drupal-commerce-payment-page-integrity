<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\History;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The tamper-evident change history assessors ask for.
 *
 * Every authorization decision, discovery, content change, baseline change,
 * settings change, alert response and check run is written here with the
 * acting user (0 for the system) and the time. Rows are never updated.
 * Routine rows expire after the configured retention; decisions and alert
 * responses never do, because they are the 6.4.3 and 12.10.5 record.
 *
 * Each row carries an HMAC over its content and the previous row's HMAC,
 * keyed with the site's hash salt, which lives in settings.php rather than
 * the database. Someone who can edit the database can change or delete rows,
 * but not without breaking the chain, which verify() finds. Deleting the
 * newest rows leaves no break inside the database; for that, the head of the
 * chain is written to the site log, which a SIEM keeps elsewhere.
 */
class EventLog {

  /**
   * Event types that record a human decision and are kept indefinitely.
   */
  public const array DECISIONS = [
    'authorized',
    'rejected',
    'revoked',
    'added',
    'baseline_accepted',
    'mode_changed',
    'settings_changed',
    'alert_acknowledged',
    'alert_resolved',
  ];

  /**
   * The lock that keeps the chain in order.
   */
  protected const string LOCK = 'commerce_payment_page_integrity_history';

  /**
   * State key: the highest row ID retention has deleted.
   */
  public const string HORIZON_STATE = 'commerce_payment_page_integrity.history_horizon';

  /**
   * The cache tag for history listings.
   */
  public const string CACHE_TAG = 'commerce_payment_page_integrity:history';

  /**
   * Constructs an EventLog.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   * @param \Drupal\Core\Lock\LockBackendInterface $lock
   *   The lock backend, which keeps the chain in order.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store, for the retention horizon.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's log channel.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    #[Autowire(service: 'lock')]
    protected LockBackendInterface $lock,
    protected StateInterface $state,
    #[Autowire(service: 'logger.channel.commerce_payment_page_integrity')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Records an event.
   *
   * @param string $type
   *   The event type, a short machine name.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string|list<\Drupal\Core\StringTranslation\TranslatableMarkup|string> $message
   *   What happened: stored as English text and shown translated, see
   *   StoredMessage. A plain string is shown as it is.
   * @param array{script_id?: int|null, page_id?: string|null, alert_id?: int|null, uid?: int, data?: array<string, mixed>} $context
   *   What the event relates to and who caused it.
   *
   * @return int
   *   The event ID.
   */
  public function log(string $type, TranslatableMarkup|string|array $message, array $context = []): int {
    $fields = [
      'created' => $this->time->getCurrentTime(),
      'type' => substr($type, 0, 32),
      'script_id' => $context['script_id'] ?? NULL,
      'page_id' => isset($context['page_id']) ? substr($context['page_id'], 0, 128) : NULL,
      'alert_id' => $context['alert_id'] ?? NULL,
      'uid' => $context['uid'] ?? 0,
      'message' => mb_substr(StoredMessage::english($message), 0, 1024),
      'message_template' => StoredMessage::encode($message),
      'data' => Json::encode($context['data'] ?? []),
    ];
    // The previous row and the new one must be read and written in order.
    $locked = $this->lock->acquire(self::LOCK, 10) || ($this->lock->wait(self::LOCK, 10) === FALSE && $this->lock->acquire(self::LOCK, 10));
    try {
      $previous = (string) Query::run($this->database->select('cppi_event', 'e')->fields('e', ['chain'])->orderBy('e.id', 'DESC')->range(0, 1))->fetchField();
      $fields['prev'] = $previous;
      $fields['chain'] = $this->mac($previous, $fields);
      $id = (int) $this->database->insert('cppi_event')->fields($fields)->execute();
    }
    finally {
      if ($locked) {
        $this->lock->release(self::LOCK);
      }
    }
    if (in_array($type, self::DECISIONS, TRUE) || str_starts_with($type, 'alert_') || $type === 'settings_changed') {
      // An external copy of the chain head, so that deleting the newest rows
      // from the database is visible too.
      $this->logger->notice('Payment page integrity history @id (@type): @message [chain @chain]', [
        '@id' => $id,
        '@type' => $type,
        '@message' => mb_strimwidth((string) $fields['message'], 0, 300, '…'),
        '@chain' => substr($fields['chain'], 0, 16),
      ]);
    }
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    return $id;
  }

  /**
   * Checks every row of the history against the chain.
   *
   * @return array{intact: bool, rows: int, first_broken: int|null, head: string}
   *   Whether the chain holds, how many rows were checked, the first row that
   *   was altered or follows a deleted one, and the newest chain value.
   */
  public function verify(): array {
    $horizon = (int) $this->state->get(self::HORIZON_STATE, 0);
    $previous = NULL;
    $count = 0;
    $broken = NULL;
    $last = 0;
    $rows = [];
    do {
      // Raw rows: the chain covers the data exactly as it was stored.
      $rows = Query::run($this->database->select('cppi_event', 'e')
        ->fields('e')
        ->condition('e.id', $last, '>')
        ->orderBy('e.id')
        ->range(0, 500)
        )
        ->fetchAll(FetchAs::Associative);
      foreach ($rows as $row) {
        $last = (int) $row['id'];
        $count++;
        $valid = hash_equals((string) $row['chain'], $this->mac((string) $row['prev'], $row));
        $linked = $previous === NULL
          || hash_equals((string) $previous['chain'], (string) $row['prev'])
          // Retention deletes routine rows older than the horizon, so links
          // across that region are not expected to hold.
          || (int) $row['id'] - 1 <= $horizon;
        if ((!$valid || !$linked) && $broken === NULL) {
          $broken = (int) $row['id'];
        }
        $previous = $row;
      }
    } while (count($rows) === 500);
    return [
      'intact' => $broken === NULL,
      'rows' => $count,
      'first_broken' => $broken,
      'head' => $previous !== NULL ? (string) $previous['chain'] : '',
    ];
  }

  /**
   * Computes the chain value of a row.
   *
   * @param string $previous
   *   The previous row's chain value.
   * @param array<string, mixed> $fields
   *   The row, with data as stored JSON.
   */
  protected function mac(string $previous, array $fields): string {
    $content = (string) json_encode([
      (int) $fields['created'],
      (string) $fields['type'],
      $fields['script_id'] !== NULL ? (int) $fields['script_id'] : NULL,
      $fields['page_id'] !== NULL ? (string) $fields['page_id'] : NULL,
      $fields['alert_id'] !== NULL ? (int) $fields['alert_id'] : NULL,
      (int) $fields['uid'],
      (string) $fields['message'],
      $fields['message_template'] !== NULL ? (string) $fields['message_template'] : NULL,
      (string) $fields['data'],
    ]);
    $key = hash('sha256', 'commerce_payment_page_integrity:history' . Settings::getHashSalt());
    return hash_hmac('sha256', $previous . "\0" . $content, $key);
  }

  /**
   * Loads events, newest first.
   *
   * @param array{script_id?: int, page_id?: string, alert_id?: int, type?: string} $filters
   *   Optional filters.
   * @param int $limit
   *   How many rows.
   * @param bool $pager
   *   Whether the rows are a page of a pager, rather than the newest $limit.
   *
   * @return list<array<string, mixed>>
   *   Rows with the data column decoded.
   */
  public function load(array $filters = [], int $limit = 50, bool $pager = FALSE): array {
    $query = $this->database->select('cppi_event', 'e')->fields('e');
    if ($pager) {
      $pager = $query->extend(PagerSelectExtender::class);
      assert($pager instanceof PagerSelectExtender);
      $query = $pager->limit($limit);
    }
    else {
      $query->range(0, $limit);
    }
    foreach (['script_id', 'page_id', 'alert_id', 'type'] as $field) {
      if (isset($filters[$field])) {
        $query->condition('e.' . $field, $filters[$field]);
      }
    }
    $query->orderBy('e.created', 'DESC')->orderBy('e.id', 'DESC');
    $rows = [];
    foreach ($query->execute() as $row) {
      $row = (array) $row;
      $row['data'] = Json::decode((string) $row['data']) ?: [];
      $rows[] = $row;
    }
    return $rows;
  }

  /**
   * Iterates every event in ID order, in chunks, for exports.
   *
   * @param int $chunk_size
   *   Rows fetched per query.
   *
   * @return \Generator<array<string, mixed>>
   *   Rows with the data column decoded.
   */
  public function iterate(int $chunk_size = 500): \Generator {
    $last = 0;
    do {
      $rows = Query::run($this->database->select('cppi_event', 'e')
        ->fields('e')
        ->condition('e.id', $last, '>')
        ->orderBy('e.id')
        ->range(0, $chunk_size)
        )
        ->fetchAll(FetchAs::Associative);
      foreach ($rows as $row) {
        $last = (int) $row['id'];
        $row['data'] = Json::decode((string) $row['data']) ?: [];
        yield $row;
      }
    } while (count($rows) === $chunk_size);
  }

  /**
   * Deletes routine events older than a timestamp.
   *
   * @param int $before
   *   The cutoff.
   *
   * @return int
   *   The number of rows deleted.
   */
  public function purge(int $before): int {
    $last = $this->database->select('cppi_event', 'e')
      ->condition('e.created', $before, '<')
      ->condition('e.type', self::DECISIONS, 'NOT IN');
    $last->addExpression('MAX([e].[id])', 'last_id');
    $horizon = (int) Query::run($last)->fetchField();
    if ($horizon > (int) $this->state->get(self::HORIZON_STATE, 0)) {
      $this->state->set(self::HORIZON_STATE, $horizon);
    }
    $deleted = (int) $this->database->delete('cppi_event')
      ->condition('created', $before, '<')
      ->condition('type', self::DECISIONS, 'NOT IN')
      ->execute();
    if ($deleted) {
      $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    }
    return $deleted;
  }

}
