<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Stores, per payment page, the header baseline and the last check result.
 */
class PageRepository {

  /**
   * The cache tag for page listings.
   */
  public const string CACHE_TAG = 'commerce_payment_page_integrity:pages';

  /**
   * Constructs a PageRepository.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected EventLog $eventLog,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Loads the stored state of a page.
   *
   * @param string $page_id
   *   The page ID.
   *
   * @return array{page_id: string, label: string, baseline_headers: array<string, list<string>>|null, baseline_by: int, baseline_at: int, last_check_at: int, last_check_status: string, last_check_http: int, last_check_message: string, last_check_template: string|null, last_headers: array<string, list<string>>, last_scripts: array<string, string|null>}|null
   *   The state, or NULL when the page has never been checked.
   */
  public function load(string $page_id): ?array {
    $row = Query::run($this->database->select('cppi_page', 'p')->fields('p')->condition('p.page_id', $page_id))->fetchAssoc();
    return $row ? $this->decode($row) : NULL;
  }

  /**
   * Loads the stored state of every page.
   *
   * @return array<string, array<string, mixed>>
   *   States keyed by page ID.
   */
  public function loadAll(): array {
    $states = [];
    foreach (Query::run($this->database->select('cppi_page', 'p')->fields('p')->orderBy('p.page_id'))->fetchAll(FetchAs::Associative) as $row) {
      $states[(string) $row['page_id']] = $this->decode($row);
    }
    return $states;
  }

  /**
   * Stores a check result.
   *
   * @param string $page_id
   *   The page ID.
   * @param string $label
   *   The page label.
   * @param string $status
   *   One of "ok", "changed", "incomplete" or "failed".
   * @param int $http_status
   *   The HTTP status received, 0 when no response.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string|list<\Drupal\Core\StringTranslation\TranslatableMarkup|string> $message
   *   A summary, or its parts: stored as English text and shown translated,
   *   see StoredMessage.
   * @param array<string, list<string>> $headers
   *   The normalized monitored headers.
   * @param array<string, string|null> $scripts
   *   Inventory key => hash of each script on the page.
   */
  public function saveCheck(string $page_id, string $label, string $status, int $http_status, TranslatableMarkup|string|array $message, array $headers, array $scripts): void {
    $this->database->merge('cppi_page')
      ->keys(['page_id' => $page_id])
      ->fields([
        'label' => mb_substr($label, 0, 255),
        'last_check_at' => $this->time->getCurrentTime(),
        'last_check_status' => $status,
        'last_check_http' => $http_status,
        'last_check_message' => mb_substr(StoredMessage::english($message), 0, 1024),
        'last_check_template' => StoredMessage::encode($message),
        'last_headers' => Json::encode($headers),
        'last_scripts' => Json::encode($scripts),
      ])
      ->execute();
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
  }

  /**
   * Sets the header baseline of a page.
   *
   * @param string $page_id
   *   The page ID.
   * @param string $label
   *   The page label.
   * @param array<string, list<string>> $headers
   *   The normalized headers to accept.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   The person accepting them, or NULL when the first check records an
   *   unreviewed baseline.
   */
  public function setBaseline(string $page_id, string $label, array $headers, ?AccountInterface $account): void {
    $uid = $account ? (int) $account->id() : 0;
    $this->database->merge('cppi_page')
      ->keys(['page_id' => $page_id])
      ->insertFields([
        'page_id' => $page_id,
        'label' => mb_substr($label, 0, 255),
        'baseline_headers' => Json::encode($headers),
        'baseline_by' => $uid,
        'baseline_at' => $this->time->getCurrentTime(),
        'last_check_at' => 0,
        'last_check_status' => '',
        'last_check_http' => 0,
        'last_check_message' => '',
        'last_headers' => Json::encode([]),
        'last_scripts' => Json::encode([]),
      ])
      ->updateFields([
        'label' => mb_substr($label, 0, 255),
        'baseline_headers' => Json::encode($headers),
        'baseline_by' => $uid,
        'baseline_at' => $this->time->getCurrentTime(),
      ])
      ->execute();
    $this->eventLog->log($account ? 'baseline_accepted' : 'baseline_recorded', $account
      ? new TranslatableMarkup('The security header baseline of @page was accepted.', ['@page' => $label])
      : new TranslatableMarkup('The first check recorded the security headers of @page as an unreviewed baseline.', ['@page' => $label]), [
        'page_id' => $page_id,
        'uid' => $uid,
        'data' => ['headers' => $headers],
      ]);
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
  }

  /**
   * Decodes a stored row.
   *
   * @param array<string, mixed> $row
   *   The row.
   *
   * @return array{page_id: string, label: string, baseline_headers: array<string, list<string>>|null, baseline_by: int, baseline_at: int, last_check_at: int, last_check_status: string, last_check_http: int, last_check_message: string, last_check_template: string|null, last_headers: array<string, list<string>>, last_scripts: array<string, string|null>}
   *   The state.
   */
  protected function decode(array $row): array {
    $baseline = $row['baseline_headers'] !== NULL && $row['baseline_headers'] !== '' ? Json::decode((string) $row['baseline_headers']) : NULL;
    return [
      'page_id' => (string) $row['page_id'],
      'label' => (string) $row['label'],
      'baseline_headers' => is_array($baseline) ? $baseline : NULL,
      'baseline_by' => (int) $row['baseline_by'],
      'baseline_at' => (int) $row['baseline_at'],
      'last_check_at' => (int) $row['last_check_at'],
      'last_check_status' => (string) $row['last_check_status'],
      'last_check_http' => (int) $row['last_check_http'],
      'last_check_message' => (string) $row['last_check_message'],
      'last_check_template' => isset($row['last_check_template']) ? (string) $row['last_check_template'] : NULL,
      'last_headers' => Json::decode((string) $row['last_headers']) ?: [],
      'last_scripts' => Json::decode((string) $row['last_scripts']) ?: [],
    ];
  }

}
