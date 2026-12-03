<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Report;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\commerce_payment_page_integrity\Privacy\Redactor;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\Merge;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Flood\FloodInterface;

/**
 * Stores violation reports, aggregated, and alerts on new kinds.
 *
 * Reports are unauthenticated: the endpoint's address is in every policy
 * header, so anyone can send them, and every field is the sender's choice.
 * Storage is therefore bounded so that a flood can neither fill the table nor
 * keep a real report out:
 *
 * - Identical reports (same page, directive, blocked resource, source and
 *   disposition) share one row with a counter.
 * - Each sender (by hashed address) may add only a few new kinds an hour, and
 *   the whole site a few hundred; beyond that, reports are only counted on
 *   one flood row per page, with one alert.
 * - Part of the site's hourly allowance is reserved for senders that have
 *   added nothing yet this hour: a real skimmer is reported by customers who
 *   have never sent a report, so a handful of flooding addresses cannot use
 *   up the room it needs.
 * - When the table is full, the least recently seen kinds make room; a new
 *   kind is never refused for lack of space.
 *
 * Alerts are grouped by page, directive and blocked origin, so made-up paths
 * do not each raise one.
 */
class ViolationRecorder {

  /**
   * The cache tag for report listings.
   */
  public const string CACHE_TAG = 'commerce_payment_page_integrity:violations';

  /**
   * Distinct report rows kept, at most.
   */
  public const int MAX_ROWS = 10000;

  /**
   * New kinds one sender may add per hour.
   */
  public const int SENDER_NEW_KINDS = 20;

  /**
   * New kinds the whole site accepts per hour from senders seen before.
   */
  public const int SITE_NEW_KINDS = 400;

  /**
   * New kinds per hour kept for senders that have added none yet.
   */
  public const int RESERVED_NEW_KINDS = 200;

  /**
   * Flood event names.
   */
  protected const string SENDER_EVENT = 'commerce_payment_page_integrity.report_kind';
  protected const string SITE_EVENT = 'commerce_payment_page_integrity.report_kind_site';
  protected const string RESERVED_EVENT = 'commerce_payment_page_integrity.report_kind_reserved';

  /**
   * Constructs a ViolationRecorder.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   The flood control service, which holds the per-hour allowances.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected AlertManager $alertManager,
    protected ScriptInventory $inventory,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected FloodInterface $flood,
  ) {}

  /**
   * Records reports for a page.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page the reports were signed for.
   * @param list<\Drupal\commerce_payment_page_integrity\Report\ViolationReport> $reports
   *   Parsed reports.
   * @param string $site_base
   *   The site base URL, to recognize local scripts.
   * @param string $sender
   *   A pseudonymous identifier of the sender, such as a keyed hash of its
   *   address; '' when unknown, which shares one allowance.
   *
   * @return int
   *   The number of reports of a kind not seen before.
   */
  public function record(SensitivePage $page, array $reports, string $site_base, string $sender = ''): int {
    if (!$reports) {
      return 0;
    }
    $now = $this->time->getCurrentTime();
    $sender = $sender !== '' ? $sender : 'unknown';
    $new = 0;
    foreach ($reports as $report) {
      $known = $this->knownScript($report->blocked, $site_base);
      $report = $this->reduce($report, $known, $site_base);
      $key = $report->aggregateKey($page->id);
      $existing = Query::run($this->database->select('cppi_violation', 'v')->fields('v', ['id', 'noise'])->condition('v.report_key', $key))->fetchAssoc();
      if ($existing) {
        $this->database->update('cppi_violation')
          ->fields(['last_seen' => $now])
          ->expression('occurrences', '[occurrences] + 1')
          ->condition('report_key', $key)
          ->execute();
        // Counted on the open alert, or alerted again once that alert was
        // resolved: a skimmer that comes back must not be silent because its
        // kind was seen before. Every inline script of a page is one kind.
        if (!(int) $existing['noise']) {
          $this->alert($page, $report, $known);
        }
        continue;
      }
      if (!$this->claimNewKind($sender)) {
        $this->countFlood($page, $now);
        continue;
      }
      $this->makeRoom();
      $noise = Redactor::isBrowserNoise($report->blocked) || Redactor::isBrowserNoise($report->sourceFile);
      $status = $this->database->merge('cppi_violation')
        ->keys(['report_key' => $key])
        ->insertFields([
          'report_key' => $key,
          'page_id' => $page->id,
          'directive' => $report->directive,
          'blocked' => mb_substr($report->blocked, 0, 512),
          'source_file' => mb_substr($report->sourceFile, 0, 512),
          'line' => $report->line,
          'column_number' => $report->column,
          'disposition' => $report->disposition,
          'sample' => mb_substr($report->sample, 0, 255),
          'document_path' => mb_substr($report->documentPath, 0, 512),
          'noise' => (int) $noise,
          'first_seen' => $now,
          'last_seen' => $now,
          'occurrences' => 1,
        ])
        ->updateFields(['last_seen' => $now])
        ->expression('occurrences', '[occurrences] + 1')
        ->execute();
      if ($status === Merge::STATUS_INSERT) {
        $new++;
        if (!$noise) {
          $this->alert($page, $report, $known);
        }
      }
    }
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    return $new;
  }

  /**
   * Takes one new-kind allowance for a sender, if there is one.
   *
   * @param string $sender
   *   The sender.
   */
  protected function claimNewKind(string $sender): bool {
    if (!$this->flood->isAllowed(self::SENDER_EVENT, self::SENDER_NEW_KINDS, 3600, $sender)) {
      return FALSE;
    }
    // A sender's first new kind this hour may use the reserve, so that the
    // site's allowance, once used up by a few senders, still has room for
    // the browsers of real customers.
    $first = $this->flood->isAllowed(self::SENDER_EVENT, 1, 3600, $sender);
    if ($this->flood->isAllowed(self::SITE_EVENT, self::SITE_NEW_KINDS, 3600, 'site')) {
      $this->flood->register(self::SITE_EVENT, 3600, 'site');
    }
    elseif ($first && $this->flood->isAllowed(self::RESERVED_EVENT, self::RESERVED_NEW_KINDS, 3600, 'site')) {
      $this->flood->register(self::RESERVED_EVENT, 3600, 'site');
    }
    else {
      return FALSE;
    }
    $this->flood->register(self::SENDER_EVENT, 3600, $sender);
    return TRUE;
  }

  /**
   * Deletes the least recently seen kinds when the table is full.
   */
  protected function makeRoom(): void {
    $excess = $this->rowCount() - self::MAX_ROWS + 1;
    if ($excess <= 0) {
      return;
    }
    $ids = Query::run($this->database->select('cppi_violation', 'v')
      ->fields('v', ['id'])
      ->condition('v.report_key', 'flood:%', 'NOT LIKE')
      ->orderBy('v.last_seen')
      ->orderBy('v.id')
      ->range(0, max(100, $excess))
      )
      ->fetchCol();
    if ($ids) {
      $this->database->delete('cppi_violation')->condition('id', $ids, 'IN')->execute();
    }
  }

  /**
   * Reduces what is kept of a report that names an unknown external URL.
   *
   * A skimmer's address carries what it steals in its path, in forms no
   * pattern recognizes reliably (base64, hex, JSON). For a URL that is
   * neither on this site nor in the inventory only the origin is kept, which
   * is what a responder needs to block it.
   *
   * @param \Drupal\commerce_payment_page_integrity\Report\ViolationReport $report
   *   The report.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord|null $known
   *   The inventory item the blocked URL refers to, if any.
   * @param string $site_base
   *   The site base URL.
   */
  protected function reduce(ViolationReport $report, ?ScriptRecord $known, string $site_base): ViolationReport {
    $blocked = $known === NULL ? self::originOnly($report->blocked, $site_base) : $report->blocked;
    $source = $report->sourceFile !== '' && $this->knownScript($report->sourceFile, $site_base) === NULL
      ? self::originOnly($report->sourceFile, $site_base)
      : $report->sourceFile;
    return $blocked === $report->blocked && $source === $report->sourceFile ? $report : $report->withResources($blocked, $source);
  }

  /**
   * Reduces an external URL to its origin; leaves local URLs and keywords.
   *
   * @param string $url
   *   The URL, already redacted.
   * @param string $site_base
   *   The site base URL.
   */
  public static function originOnly(string $url, string $site_base): string {
    $parts = parse_url($url);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || ScriptExtractor::localPath($url, $site_base) !== NULL) {
      return $url;
    }
    $path = $parts['path'] ?? '';
    return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($path !== '' && $path !== '/' ? '/…' : '');
  }

  /**
   * Lists reports, most recent first.
   *
   * @param array{page_id?: string, directive?: string, include_noise?: bool} $filters
   *   Optional filters.
   * @param int|null $limit
   *   Page size for a pager, or NULL for all.
   *
   * @return list<array<string, mixed>>
   *   Rows.
   */
  public function list(array $filters = [], ?int $limit = 50): array {
    $query = $this->database->select('cppi_violation', 'v')->fields('v');
    if ($limit !== NULL) {
      $pager = $query->extend(PagerSelectExtender::class);
      assert($pager instanceof PagerSelectExtender);
      $query = $pager->limit($limit);
    }
    if (!empty($filters['page_id'])) {
      $query->condition('v.page_id', $filters['page_id']);
    }
    if (!empty($filters['directive'])) {
      $query->condition('v.directive', $filters['directive']);
    }
    if (empty($filters['include_noise'])) {
      $query->condition('v.noise', 0);
    }
    $query->orderBy('v.last_seen', 'DESC')->orderBy('v.id', 'DESC');
    return array_values(Query::run($query)->fetchAll(FetchAs::Associative));
  }

  /**
   * Deletes reports last seen before a timestamp.
   *
   * @param int $before
   *   The cutoff.
   *
   * @return int
   *   The number of rows deleted.
   */
  public function purge(int $before): int {
    $deleted = (int) $this->database->delete('cppi_violation')->condition('last_seen', $before, '<')->execute();
    if ($deleted) {
      $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
    }
    return $deleted;
  }

  /**
   * Counts stored rows.
   */
  public function rowCount(): int {
    return (int) Query::run($this->database->select('cppi_violation', 'v')->countQuery())->fetchField();
  }

  /**
   * Raises, or counts on an open one, the alert for a new kind of violation.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param \Drupal\commerce_payment_page_integrity\Report\ViolationReport $report
   *   The report.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord|null $known
   *   The inventory item the report is about, if any.
   */
  protected function alert(SensitivePage $page, ViolationReport $report, ?ScriptRecord $known): void {
    $ran = $report->disposition === 'report';
    $arguments = ['@script' => $report->blocked, '@page' => $page->label, '@directive' => $report->directive];
    if (!$report->isScript()) {
      // Images, styles, connections and frames: reported, by directive.
      $severity = AlertSeverity::Notice;
      $summary = $ran
        ? new TranslatableMarkup('An unverified browser report says @script was loaded on @page against the policy (@directive, report-only).', $arguments)
        : new TranslatableMarkup('An unverified browser report says @script was blocked on @page (@directive).', $arguments);
    }
    elseif ($known !== NULL && $known->status === ScriptStatus::Pending) {
      // Expected until the reviewer gets to it; the inventory already shows it.
      $severity = AlertSeverity::Notice;
      $summary = $ran
        ? new TranslatableMarkup('Script @script, awaiting review, was reported on @page.', $arguments)
        : new TranslatableMarkup('Script @script, awaiting review, was blocked on @page.', $arguments);
    }
    else {
      $severity = AlertSeverity::Warning;
      // Browsers report a keyword rather than a URL for code that has none.
      $summary = match ($ran ? 'ran:' . $report->blocked : 'blocked:' . $report->blocked) {
        'ran:inline' => new TranslatableMarkup('An unauthorized inline script ran on @page, says an unverified browser report (@directive, report-only).', $arguments),
        'ran:eval' => new TranslatableMarkup('A call to eval() ran on @page, says an unverified browser report (@directive, report-only).', $arguments),
        'ran:wasm-eval' => new TranslatableMarkup('WebAssembly was compiled on @page, says an unverified browser report (@directive, report-only).', $arguments),
        'ran:trusted-types-policy', 'ran:trusted-types-sink' => new TranslatableMarkup('A Trusted Types violation on @page, says an unverified browser report (@directive, report-only).', $arguments),
        'blocked:inline' => new TranslatableMarkup('An unauthorized inline script was blocked on @page, says an unverified browser report (@directive).', $arguments),
        'blocked:eval' => new TranslatableMarkup('A call to eval() was blocked on @page, says an unverified browser report (@directive).', $arguments),
        'blocked:wasm-eval' => new TranslatableMarkup('WebAssembly compilation was blocked on @page, says an unverified browser report (@directive).', $arguments),
        'blocked:trusted-types-policy', 'blocked:trusted-types-sink' => new TranslatableMarkup('A Trusted Types violation was blocked on @page, says an unverified browser report (@directive).', $arguments),
        default => $ran
          ? new TranslatableMarkup('Unauthorized script @script ran on @page, says an unverified browser report (@directive, report-only).', $arguments)
          : new TranslatableMarkup('Unauthorized script @script was blocked on @page, says an unverified browser report (@directive).', $arguments),
      };
    }
    // One alert per page, directive, outcome and blocked origin: further
    // kinds from the same origin count on it rather than raising more.
    $subject = implode('|', [$page->id, $report->directive, $report->disposition, $report->blockedOrigin()]);
    $this->alertManager->raise('violation', $subject, $severity, $summary, [
      'directive' => $report->directive,
      'blocked' => $report->blocked,
      'source_file' => $report->sourceFile,
      'line' => $report->line,
      'sample' => $report->sample,
      'disposition' => $report->disposition,
    ], $page->id, $known?->id);
  }

  /**
   * Finds the inventory item a blocked URL refers to, if any.
   *
   * @param string $blocked
   *   The reduced blocked URL.
   * @param string $site_base
   *   The site base URL.
   */
  protected function knownScript(string $blocked, string $site_base): ?ScriptRecord {
    if (!str_starts_with($blocked, 'https://') && !str_starts_with($blocked, 'http://')) {
      return NULL;
    }
    $local = ScriptExtractor::localPath($blocked, $site_base);
    $key = $local !== NULL ? ObservedScript::keyFor(ScriptType::File, $local) : ObservedScript::keyFor(ScriptType::External, $blocked);
    return $this->inventory->loadByKey($key);
  }

  /**
   * Counts a report that was over the allowances, on the page's flood row.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param int $now
   *   The current time.
   */
  protected function countFlood(SensitivePage $page, int $now): void {
    // Within the 64 characters of the key column: MariaDB refuses longer.
    $key = 'flood:' . substr(hash('sha256', $page->id), 0, 32);
    $this->database->merge('cppi_violation')
      ->keys(['report_key' => $key])
      ->insertFields([
        'report_key' => $key,
        'page_id' => $page->id,
        'directive' => 'flood',
        'blocked' => 'Reports of new kinds over the hourly allowance, counted only',
        'source_file' => '',
        'line' => 0,
        'column_number' => 0,
        'disposition' => 'report',
        'sample' => '',
        'document_path' => '',
        'noise' => 0,
        'first_seen' => $now,
        'last_seen' => $now,
        'occurrences' => 1,
      ])
      ->updateFields(['last_seen' => $now])
      ->expression('occurrences', '[occurrences] + 1')
      ->execute();
    $this->alertManager->raise('violation_flood', $page->id, AlertSeverity::Warning,
      new TranslatableMarkup('More violation reports of new kinds arrived for @page than the hourly allowance; the rest are only being counted. Someone may be sending made-up reports, or something changed on the page.', ['@page' => $page->label]),
      [], $page->id);
  }

}
