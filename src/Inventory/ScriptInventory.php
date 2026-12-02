<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Database\Query\PagerSelectExtender;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\State\StateInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The payment page script inventory (PCI DSS 6.4.3).
 *
 * Holds every script seen on a payment page with its source, content hash,
 * first and last sighting, the pages it appeared on, and its authorization:
 * the written justification, who decided and when, and the exact content
 * version authorized. Observations from customer page views, from the
 * scheduled check and from AJAX responses all arrive through
 * recordObservation(), which is also where new and changed scripts are
 * detected and alerted (PCI DSS 11.6.1).
 */
class ScriptInventory {

  /**
   * The cache tag for anything derived from the inventory.
   */
  public const string CACHE_TAG = 'commerce_payment_page_integrity:scripts';

  /**
   * State key recording that a person has reviewed at least one script.
   */
  public const string REVIEWED_STATE = 'commerce_payment_page_integrity.inventory_reviewed';

  /**
   * Unreviewed external scripts with a query string kept per page, at most.
   */
  public const int MAX_PENDING_EXTERNAL = 25;

  /**
   * Cache ID of the authorization map.
   */
  private const string MAP_CID = 'commerce_payment_page_integrity:authorization_map';

  /**
   * The authorization map, once loaded for this request.
   *
   * @var array<string, array{status: string, authorized_hash: string|null, sri_hash: string|null, type: string, identifier: string}>|null
   */
  protected ?array $map = NULL;

  /**
   * Constructs a ScriptInventory.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\LibraryFileMap $libraryFileMap
   *   The library file map.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagsInvalidator
   *   The cache tags invalidator.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected AlertManager $alertManager,
    protected EventLog $eventLog,
    protected LibraryFileMap $libraryFileMap,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * Records the scripts seen on a payment page.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript> $scripts
   *   The scripts seen. A NULL hash means the content was not available, which
   *   is never treated as a change.
   * @param string $source
   *   One of "live", "probe" or "ajax".
   *
   * @return array{new: list<int>, changed: list<int>, unauthorized: list<int>, unrecorded: list<string>}
   *   IDs of items created, items whose content changed, and items present on
   *   the page that are not authorized; and the keys of scripts not
   *   inventoried because too many of their kind already await review, which
   *   are not authorized either.
   */
  public function recordObservation(SensitivePage $page, array $scripts, string $source): array {
    $result = ['new' => [], 'changed' => [], 'unauthorized' => [], 'unrecorded' => []];
    if (!$scripts) {
      return $result;
    }
    $now = $this->time->getCurrentTime();
    $reviewed = (bool) $this->state->get(self::REVIEWED_STATE, FALSE);
    $by_key = [];
    foreach ($scripts as $script) {
      $by_key[$script->key()] = $script;
    }
    $existing = $this->loadMultipleByKeys(array_keys($by_key));

    $max_inline = max(1, (int) $this->settings('inventory.max_pending_inline'));
    $pending_inline = NULL;
    $pending_external = NULL;

    foreach ($by_key as $key => $script) {
      $record = $existing[$key] ?? NULL;
      // A URL covered by an "any query string" authorization is that item.
      if ($record === NULL && ($pattern = $script->patternKey()) !== NULL) {
        $record = $this->loadByKey($pattern);
      }
      if ($record === NULL) {
        if ($script->type === ScriptType::External && str_contains($script->identifier, '?')) {
          // A vendor URL with a per-request query string would otherwise
          // become a new item on every view.
          $pending_external ??= $this->countPendingExternal($page->id);
          if ($pending_external >= self::MAX_PENDING_EXTERNAL) {
            $this->alertManager->raise('dynamic_external_script', $page->id, AlertSeverity::Warning,
              new TranslatableMarkup('More than @limit unreviewed external scripts with query strings were seen on @page. A vendor URL with a per-request value creates a new one on every view; authorize one of them for any query string.', [
                '@limit' => self::MAX_PENDING_EXTERNAL,
                '@page' => $page->label,
              ]),
              ['limit' => self::MAX_PENDING_EXTERNAL, 'example' => $script->identifier], $page->id);
            $result['unrecorded'][] = $key;
            continue;
          }
          $pending_external++;
        }
        if ($script->type === ScriptType::Inline) {
          // A script that embeds per-customer data has a new hash on every
          // view. Stop recording those individually and say what is wrong.
          $pending_inline ??= $this->countPendingInline($page->id);
          if ($pending_inline >= $max_inline) {
            $this->alertManager->raise('dynamic_inline_script', $page->id, AlertSeverity::Warning,
              new TranslatableMarkup('More than @limit unreviewed inline scripts were seen on @page. An inline script that embeds per-customer data has a new hash on every view and can never be authorized; move the data into drupalSettings.', [
                '@limit' => $max_inline,
                '@page' => $page->label,
              ]),
              ['limit' => $max_inline], $page->id);
            $result['unrecorded'][] = $key;
            continue;
          }
          $pending_inline++;
        }
        $record = $this->create($script, $source, $now);
        if ($record === NULL) {
          continue;
        }
        $result['new'][] = $record->id;
        $arguments = ['@script' => $record->label(), '@page' => $page->label];
        $this->eventLog->log('discovered', $source === 'probe'
          ? new TranslatableMarkup('Script @script was first seen on @page by the scheduled check.', $arguments)
          : new TranslatableMarkup('Script @script was first seen on @page in a customer page view.', $arguments), [
            'script_id' => $record->id,
            'page_id' => $page->id,
            'data' => ['hash' => $script->hash, 'source' => $source],
          ]);
        if ($reviewed) {
          $this->alertManager->raise('unauthorized_script', $record->key, AlertSeverity::Warning,
            new TranslatableMarkup('Unauthorized script @script appeared on @page.', [
              '@script' => $record->shortLabel(),
              '@page' => $page->label,
            ]),
            [
              'identifier' => $record->identifier,
              'type' => $record->type->value,
              'hash' => $script->hash,
              'source' => $source,
            ],
            $page->id, $record->id);
        }
        else {
          $this->alertManager->raise('initial_inventory', 'initial', AlertSeverity::Notice,
            new TranslatableMarkup('Payment page scripts were found and are waiting for review. Review and authorize them before switching the policy to report-only.'),
            [], NULL, NULL);
        }
      }
      else {
        $this->touch($record, $script, $now);
        if ($script->hash !== NULL && $record->currentHash !== NULL && !hash_equals($record->currentHash, $script->hash)) {
          $result['changed'][] = $record->id;
          $this->recordChange($record, $script->hash, $page, $source);
        }
        if ($record->status === ScriptStatus::Rejected) {
          $this->alertManager->raise('rejected_script', $record->key, AlertSeverity::Warning,
            new TranslatableMarkup('Rejected script @script is on @page again.', [
              '@script' => $record->shortLabel(),
              '@page' => $page->label,
            ]),
            ['identifier' => $record->identifier], $page->id, $record->id);
        }
      }
      if ($record->status !== ScriptStatus::Authorized) {
        $result['unauthorized'][] = $record->id;
      }
      $this->database->merge('cppi_script_page')
        ->keys(['script_id' => $record->id, 'page_id' => $page->id])
        ->insertFields(['script_id' => $record->id, 'page_id' => $page->id, 'first_seen' => $now, 'last_seen' => $now])
        ->updateFields(['last_seen' => $now])
        ->execute();
    }
    $this->invalidate();
    return $result;
  }

  /**
   * Adds an external script source by hand.
   *
   * Scripts that an authorized script loads at run time never appear in the
   * page markup; under the allowlist policy their origin must be authorized
   * before they can run, so they are added here, already authorized.
   *
   * @param string $url
   *   The absolute https URL or origin.
   * @param string $justification
   *   The written justification.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person adding it.
   *
   * @return int
   *   The item ID.
   */
  public function addExternal(string $url, string $justification, AccountInterface $account): int {
    $script = new ObservedScript(ScriptType::External, $url, NULL, NULL, $url);
    $record = $this->loadByKey($script->key()) ?? $this->create($script, 'manual', $this->time->getCurrentTime());
    if ($record === NULL) {
      throw new \RuntimeException('The script could not be added.');
    }
    $this->eventLog->log('added', new TranslatableMarkup('External script source @url was added by hand.', [
      '@url' => $url,
    ]), [
      'script_id' => $record->id,
      'uid' => (int) $account->id(),
    ]);
    $this->authorize($record->id, $justification, $account, ['monitoring' => 'origin']);
    return $record->id;
  }

  /**
   * Authorizes an item, or re-authorizes a changed one.
   *
   * @param int $id
   *   The item ID.
   * @param string $justification
   *   The written business or technical justification.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person authorizing.
   * @param array{monitoring?: string, sri_hash?: string|null, expected_hash?: string|null, content_hash?: string, via?: string} $options
   *   The decision's options:
   *   - monitoring, sri_hash: for external scripts, "hash" or "origin"
   *     monitoring, and an integrity value to pin in the page (NULL for none).
   *   - expected_hash: the content hash the reviewer was shown. When the
   *     content changed since, the authorization is refused.
   *   - content_hash: for a local file, the hash of the file as it is now,
   *     read from disk by the caller (a deployment step); it becomes both
   *     the current and the authorized version.
   *   - via: how the decision was made, for the history, such as "drush".
   *
   * @throws \Drupal\commerce_payment_page_integrity\Inventory\ContentChangedException
   *   When expected_hash no longer matches the current content.
   */
  public function authorize(int $id, string $justification, AccountInterface $account, array $options = []): void {
    $record = $this->load($id);
    $justification = trim($justification);
    if ($record === NULL || $justification === '') {
      throw new \InvalidArgumentException('An existing script and a justification are required.');
    }
    if (array_key_exists('expected_hash', $options) && $options['expected_hash'] !== $record->currentHash) {
      throw new ContentChangedException('The content changed while it was being reviewed.');
    }
    if (isset($options['content_hash']) && $record->type === ScriptType::File && Integrity::isValid($options['content_hash'])) {
      if ($record->currentHash === NULL || !hash_equals($record->currentHash, $options['content_hash'])) {
        $this->database->update('cppi_script')->fields(['current_hash' => $options['content_hash']])->condition('id', $id)->execute();
        $record = $this->load($id) ?? $record;
      }
    }
    $monitoring = $record->monitoring;
    $sri_hash = $record->sriHash;
    if ($record->type === ScriptType::External) {
      $monitoring = in_array($options['monitoring'] ?? $monitoring, [
        'hash',
        'origin',
      ], TRUE) ? ($options['monitoring'] ?? $monitoring) : 'hash';
      if (array_key_exists('sri_hash', $options)) {
        $sri_hash = $options['sri_hash'];
        if ($sri_hash !== NULL && !Integrity::isValid($sri_hash)) {
          throw new \InvalidArgumentException('The integrity value is not a valid SRI hash.');
        }
      }
    }
    $now = $this->time->getCurrentTime();
    $was_changed = $record->isChanged();
    $this->database->update('cppi_script')
      ->fields([
        'status' => ScriptStatus::Authorized->value,
        'justification' => $justification,
        'authorized_by' => (int) $account->id(),
        'authorized_at' => $now,
        // The authorization covers exactly the content seen at this moment.
        'authorized_hash' => $monitoring === 'origin' ? NULL : $record->currentHash,
        'monitoring' => $monitoring,
        'sri_hash' => $sri_hash,
      ])
      ->condition('id', $id)
      ->execute();
    $this->state->set(self::REVIEWED_STATE, TRUE);
    $arguments = ['@script' => $record->label(), '@justification' => $justification];
    $this->eventLog->log('authorized', $was_changed
      ? new TranslatableMarkup('@script was re-authorized after its content changed. Justification: @justification', $arguments)
      : new TranslatableMarkup('@script was authorized. Justification: @justification', $arguments), [
        'script_id' => $id,
        'uid' => (int) $account->id(),
        'data' => [
          'hash' => $monitoring === 'origin' ? NULL : $record->currentHash,
          'previous_hash' => $record->authorizedHash,
          'monitoring' => $monitoring,
          'sri_hash' => $sri_hash,
          'justification' => $justification,
          'account_name' => $account->getAccountName(),
          'via' => $options['via'] ?? 'form',
        ],
      ]);
    // The decision is a person's response to the alerts about this script.
    if ($was_changed) {
      $this->alertManager->resolveOpen('script_changed', $record->key, new TranslatableMarkup('The new content was re-authorized by @name.', [
        '@name' => $account->getAccountName(),
      ]), $account);
    }
    $this->alertManager->resolveOpen('unauthorized_script', $record->key, new TranslatableMarkup('Authorized by @name.', [
      '@name' => $account->getAccountName(),
    ]), $account);
    $this->alertManager->resolveOpen('content_unconfirmed', $record->key, new TranslatableMarkup('Content confirmed by @name.', [
      '@name' => $account->getAccountName(),
    ]), $account);
    $this->invalidate();
  }

  /**
   * Authorizes an external URL for any query string.
   *
   * For vendor URLs that carry a per-request value: one authorization, under
   * the URL without its query and "?*", covers every variant, which are
   * allowed by it from then on. Its content is monitored by source only,
   * because each variant may differ.
   *
   * @param int $id
   *   An external item whose URL has a query string.
   * @param string $justification
   *   The written justification.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person authorizing.
   *
   * @return int
   *   The ID of the "any query string" item.
   */
  public function authorizeAnyQuery(int $id, string $justification, AccountInterface $account): int {
    $record = $this->load($id);
    if ($record === NULL || $record->type !== ScriptType::External || !str_contains($record->identifier, '?')) {
      throw new \InvalidArgumentException('Only an external URL with a query string can be authorized for any query string.');
    }
    $pattern = ObservedScript::pattern($record->identifier);
    $script = new ObservedScript(ScriptType::External, $pattern, NULL, NULL, $pattern);
    $item = $this->loadByKey($script->key()) ?? $this->create($script, 'manual', $this->time->getCurrentTime());
    if ($item === NULL) {
      throw new \RuntimeException('The pattern could not be added.');
    }
    $this->authorize($item->id, $justification, $account, ['monitoring' => 'origin']);
    // The variants already in the inventory are covered by the same decision.
    foreach ($this->list(['status' => ScriptStatus::Pending->value, 'type' => ScriptType::External->value], NULL) as $variant) {
      if (str_starts_with($variant->identifier, strtok($record->identifier, '?') . '?')) {
        $this->authorize($variant->id, $justification, $account, ['monitoring' => 'origin']);
      }
    }
    return $item->id;
  }

  /**
   * Rejects an item.
   *
   * @param int $id
   *   The item ID.
   * @param string $reason
   *   Why it was rejected.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person rejecting.
   */
  public function reject(int $id, string $reason, AccountInterface $account): void {
    $this->decide($id, ScriptStatus::Rejected, 'rejected', $reason, $account);
  }

  /**
   * Withdraws an authorization; the item goes back to awaiting review.
   *
   * @param int $id
   *   The item ID.
   * @param string $reason
   *   Why the authorization was withdrawn.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person revoking.
   */
  public function revoke(int $id, string $reason, AccountInterface $account): void {
    $this->decide($id, ScriptStatus::Pending, 'revoked', $reason, $account);
  }

  /**
   * Loads an item.
   *
   * @param int $id
   *   The item ID.
   */
  public function load(int $id): ?ScriptRecord {
    $row = Query::run($this->database->select('cppi_script', 's')->fields('s')->condition('s.id', $id))->fetchAssoc();
    return $row ? ScriptRecord::fromRow($row) : NULL;
  }

  /**
   * Loads an item by inventory key.
   *
   * @param string $key
   *   The inventory key.
   */
  public function loadByKey(string $key): ?ScriptRecord {
    return $this->loadMultipleByKeys([$key])[$key] ?? NULL;
  }

  /**
   * Loads items by inventory key.
   *
   * @param list<string> $keys
   *   Inventory keys.
   *
   * @return array<string, \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord>
   *   Records keyed by inventory key.
   */
  public function loadMultipleByKeys(array $keys): array {
    $records = [];
    foreach (array_chunk(array_values(array_unique($keys)), 200) as $chunk) {
      $rows = Query::run($this->database->select('cppi_script', 's')->fields('s')->condition('s.script_key', $chunk, 'IN'))->fetchAll(FetchAs::Associative);
      foreach ($rows as $row) {
        $record = ScriptRecord::fromRow($row);
        $records[$record->key] = $record;
      }
    }
    return $records;
  }

  /**
   * Lists items for the admin UI.
   *
   * @param array{status?: string, type?: string, page_id?: string, changed?: bool} $filters
   *   Optional filters.
   * @param int|null $limit
   *   Page size for a pager, or NULL for all.
   *
   * @return list<\Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord>
   *   The records, most recently seen first.
   */
  public function list(array $filters = [], ?int $limit = 50): array {
    $query = $this->database->select('cppi_script', 's')->fields('s');
    if ($limit !== NULL) {
      $pager = $query->extend(PagerSelectExtender::class);
      assert($pager instanceof PagerSelectExtender);
      $query = $pager->limit($limit);
    }
    if (!empty($filters['status'])) {
      $query->condition('s.status', $filters['status']);
    }
    if (!empty($filters['type'])) {
      $query->condition('s.type', $filters['type']);
    }
    if (!empty($filters['page_id'])) {
      $query->innerJoin('cppi_script_page', 'p', '[p].[script_id] = [s].[id]');
      $query->condition('p.page_id', $filters['page_id']);
    }
    if (!empty($filters['changed'])) {
      $query->condition('s.status', ScriptStatus::Authorized->value);
      $query->condition('s.monitoring', 'hash');
      $query->isNotNull('s.authorized_hash');
      $query->where('[s].[authorized_hash] <> [s].[current_hash]');
    }
    $query->orderBy('s.last_seen', 'DESC')->orderBy('s.id', 'DESC');
    return array_values(array_map(ScriptRecord::fromRow(...), Query::run($query)->fetchAll(FetchAs::Associative)));
  }

  /**
   * Iterates every item in ID order, in chunks, for exports.
   *
   * @return \Generator<\Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord>
   *   The records.
   */
  public function iterate(): \Generator {
    $last = 0;
    do {
      $rows = Query::run($this->database->select('cppi_script', 's')->fields('s')->condition('s.id', $last, '>')->orderBy('s.id')->range(0, 500))->fetchAll(FetchAs::Associative);
      foreach ($rows as $row) {
        $record = ScriptRecord::fromRow($row);
        $last = $record->id;
        yield $record;
      }
    } while (count($rows) === 500);
  }

  /**
   * Returns the pages an item was seen on.
   *
   * @param int $id
   *   The item ID.
   *
   * @return list<array{page_id: string, first_seen: int, last_seen: int}>
   *   Sightings, most recent first.
   */
  public function pagesFor(int $id): array {
    $rows = Query::run($this->database->select('cppi_script_page', 'p')
      ->fields('p', ['page_id', 'first_seen', 'last_seen'])
      ->condition('p.script_id', $id)
      ->orderBy('p.last_seen', 'DESC')
      )
      ->fetchAll(FetchAs::Associative);
    return array_values(array_map(static fn (array $row): array => [
      'page_id' => (string) $row['page_id'],
      'first_seen' => (int) $row['first_seen'],
      'last_seen' => (int) $row['last_seen'],
    ], $rows));
  }

  /**
   * Counts the pages each of several items was seen on.
   *
   * @param list<int> $ids
   *   Item IDs.
   *
   * @return array<int, int>
   *   Page counts keyed by item ID; items never seen are absent.
   */
  public function pageCounts(array $ids): array {
    if (!$ids) {
      return [];
    }
    $query = $this->database->select('cppi_script_page', 'p');
    $query->addField('p', 'script_id');
    $query->addExpression('COUNT(*)', 'total');
    $query->condition('p.script_id', $ids, 'IN');
    $query->groupBy('p.script_id');
    return array_map('intval', Query::run($query)->fetchAllKeyed());
  }

  /**
   * Counts items by status, and authorized items whose content changed.
   *
   * @return array<string, int>
   *   Counts keyed by status value, plus "changed".
   */
  public function counts(): array {
    $counts = array_fill_keys(array_map(static fn (ScriptStatus $status): string => $status->value, ScriptStatus::cases()), 0);
    $query = $this->database->select('cppi_script', 's');
    $query->addField('s', 'status');
    $query->addExpression('COUNT(*)', 'total');
    $query->groupBy('s.status');
    foreach (Query::run($query)->fetchAllKeyed() as $status => $total) {
      $counts[$status] = (int) $total;
    }
    $changed = Query::run($this->database->select('cppi_script', 's')
      ->condition('s.status', ScriptStatus::Authorized->value)
      ->condition('s.monitoring', 'hash')
      ->isNotNull('s.authorized_hash')
      ->where('[s].[authorized_hash] <> [s].[current_hash]')
      ->countQuery()
      )
      ->fetchField();
    $counts['changed'] = (int) $changed;
    return $counts;
  }

  /**
   * Returns the authorization map used on every payment page view.
   *
   * @return array<string, array{status: string, authorized_hash: string|null, sri_hash: string|null, type: string, identifier: string}>
   *   Authorized and rejected items keyed by inventory key.
   */
  public function authorizationMap(): array {
    if ($this->map !== NULL) {
      return $this->map;
    }
    $cached = $this->cache->get(self::MAP_CID);
    if ($cached && is_array($cached->data)) {
      return $this->map = $cached->data;
    }
    $map = [];
    $rows = Query::run($this->database->select('cppi_script', 's')
      ->fields('s', ['script_key', 'status', 'authorized_hash', 'sri_hash', 'type', 'identifier', 'monitoring'])
      ->condition('s.status', ScriptStatus::Authorized->value)
      )
      ->fetchAll(FetchAs::Associative);
    foreach ($rows as $row) {
      $map[(string) $row['script_key']] = [
        'status' => (string) $row['status'],
        'authorized_hash' => $row['authorized_hash'] !== NULL && $row['authorized_hash'] !== '' ? (string) $row['authorized_hash'] : NULL,
        'sri_hash' => $row['sri_hash'] !== NULL && $row['sri_hash'] !== '' ? (string) $row['sri_hash'] : NULL,
        'type' => (string) $row['type'],
        'identifier' => (string) $row['identifier'],
        'monitoring' => (string) $row['monitoring'],
      ];
    }
    $this->cache->set(self::MAP_CID, $map, CacheBackendInterface::CACHE_PERMANENT, [self::CACHE_TAG]);
    return $this->map = $map;
  }

  /**
   * Returns the hashes of authorized inline scripts.
   *
   * @return list<string>
   *   SRI-format hashes.
   */
  public function authorizedInlineHashes(): array {
    $hashes = [];
    foreach ($this->authorizationMap() as $entry) {
      if ($entry['type'] === ScriptType::Inline->value) {
        $hashes[] = $entry['identifier'];
      }
    }
    sort($hashes);
    return $hashes;
  }

  /**
   * Returns CSP host sources for authorized external scripts.
   *
   * @return list<string>
   *   Origins such as "https://js.example.test".
   */
  public function authorizedExternalSources(): array {
    $sources = [];
    foreach ($this->authorizationMap() as $entry) {
      if ($entry['type'] !== ScriptType::External->value) {
        continue;
      }
      $parts = parse_url($entry['identifier']);
      if (!$parts || empty($parts['host']) || empty($parts['scheme'])) {
        continue;
      }
      $origin = strtolower($parts['scheme']) . '://' . strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
      $path = $parts['path'] ?? '';
      // A script is allowed at its own address only (or, for a source added
      // by hand with a path ending in "/", under that path), not everything
      // its host serves: a shared CDN serves anyone's scripts.
      $sources[] = $path !== '' && $path !== '/' && preg_match('#^/[A-Za-z0-9._~!$&\'()*+=:@%/-]*$#', $path)
        ? $origin . $path
        : $origin;
    }
    $sources = array_values(array_unique($sources));
    sort($sources);
    return $sources;
  }

  /**
   * Returns the paths of authorized local files.
   *
   * @return list<string>
   *   Paths relative to the Drupal root.
   */
  public function authorizedLocalPaths(): array {
    $paths = [];
    foreach ($this->authorizationMap() as $entry) {
      if ($entry['type'] === ScriptType::File->value) {
        $paths[] = $entry['identifier'];
      }
    }
    sort($paths);
    return $paths;
  }

  /**
   * Inserts a new item.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript $script
   *   The script.
   * @param string $source
   *   How it was discovered.
   * @param int $now
   *   The current time.
   */
  protected function create(ObservedScript $script, string $source, int $now): ?ScriptRecord {
    $libraries = $script->type === ScriptType::Inline ? [] : $this->libraryFileMap->librariesFor($script->identifier);
    try {
      $this->database->insert('cppi_script')
        ->fields([
          'script_key' => $script->key(),
          'type' => $script->type->value,
          'identifier' => mb_substr($script->identifier, 0, 2048),
          'status' => ScriptStatus::Pending->value,
          'current_hash' => $script->hash,
          'authorized_hash' => NULL,
          'sri_hash' => NULL,
          'monitoring' => 'hash',
          'justification' => '',
          'authorized_by' => 0,
          'authorized_at' => 0,
          'first_seen' => $now,
          'last_seen' => $now,
          'discovered_via' => $source,
          'libraries' => Json::encode($libraries),
          'excerpt' => (string) $script->excerpt,
        ])
        ->execute();
    }
    catch (IntegrityConstraintViolationException) {
      // Another request recorded the same script a moment ago.
      return $this->loadByKey($script->key());
    }
    return $this->loadByKey($script->key());
  }

  /**
   * Updates the last sighting and fills in a hash seen for the first time.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord $record
   *   The item.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript $script
   *   The observation.
   * @param int $now
   *   The current time.
   */
  protected function touch(ScriptRecord $record, ObservedScript $script, int $now): void {
    $fields = ['last_seen' => $now];
    if ($record->currentHash === NULL && $script->hash !== NULL) {
      $fields['current_hash'] = $script->hash;
      // A script authorized by its address before anyone saw its content is
      // not bound to whatever arrives first: that could already be a
      // compromised version. A person confirms the content.
      if ($record->status === ScriptStatus::Authorized && $record->monitoring === 'hash' && $record->authorizedHash === NULL) {
        $this->alertManager->raise('content_unconfirmed', $record->key, AlertSeverity::Notice,
          new TranslatableMarkup('The content of @script, authorized by its address, was downloaded for the first time. Review it and confirm the authorization to start alerting on changes.', [
            '@script' => $record->shortLabel(),
          ]),
          ['identifier' => $record->identifier, 'hash' => $script->hash], NULL, $record->id);
      }
    }
    $this->database->update('cppi_script')->fields($fields)->condition('id', $record->id)->execute();
  }

  /**
   * Records new content for an item and alerts when it was authorized.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord $record
   *   The item.
   * @param string $hash
   *   The new hash.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   Where it was seen.
   * @param string $source
   *   How it was seen.
   */
  protected function recordChange(ScriptRecord $record, string $hash, SensitivePage $page, string $source): void {
    $this->database->update('cppi_script')->fields(['current_hash' => $hash])->condition('id', $record->id)->execute();
    $arguments = ['@script' => $record->label(), '@page' => $page->label];
    $this->eventLog->log('content_changed', $source === 'probe'
      ? new TranslatableMarkup('The content of @script changed (seen on @page by the scheduled check).', $arguments)
      : new TranslatableMarkup('The content of @script changed (seen on @page in a customer page view).', $arguments), [
        'script_id' => $record->id,
        'page_id' => $page->id,
        'data' => ['from' => $record->currentHash, 'to' => $hash, 'authorized' => $record->authorizedHash],
      ]);
    if ($record->status === ScriptStatus::Pending) {
      // Whoever reviews it must see the version that is served now.
      $this->alertManager->raise('pending_script_changed', $record->key, AlertSeverity::Notice,
        new TranslatableMarkup('The content of @script, awaiting review, changed on @page.', [
          '@script' => $record->shortLabel(),
          '@page' => $page->label,
        ]),
        ['identifier' => $record->identifier, 'from' => $record->currentHash, 'to' => $hash], $page->id, $record->id);
      return;
    }
    if ($record->status !== ScriptStatus::Authorized || $record->monitoring !== 'hash' || $record->authorizedHash === NULL) {
      return;
    }
    if (hash_equals($record->authorizedHash, $hash)) {
      // Back to the authorized version: noted on the alert, which stays for
      // a person to resolve, because the change itself still happened.
      $this->alertManager->resolveOpen('script_changed', $record->key, new TranslatableMarkup('The content returned to the authorized version.'));
      return;
    }
    $blocked = $record->type === ScriptType::File && $this->settings('mode') === 'enforce' && ($this->settings('policy.changed_script_action') !== 'allow' || $this->settings('policy.local_sri'));
    $this->alertManager->raise('script_changed', $record->key, AlertSeverity::Warning,
      $blocked
        ? new TranslatableMarkup('Authorized script @script changed and needs re-authorization; it is blocked until then.', [
          '@script' => $record->shortLabel(),
        ])
        : new TranslatableMarkup('Authorized script @script changed and needs re-authorization.', [
          '@script' => $record->shortLabel(),
        ]),
      [
        'identifier' => $record->identifier,
        'authorized' => $record->authorizedHash,
        'current' => $hash,
        'source' => $source,
      ],
      $page->id, $record->id);
  }

  /**
   * Applies a status decision.
   *
   * @param int $id
   *   The item ID.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus $status
   *   The new status.
   * @param string $event
   *   The history event type.
   * @param string $reason
   *   The reason given.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The person deciding.
   */
  protected function decide(int $id, ScriptStatus $status, string $event, string $reason, AccountInterface $account): void {
    $record = $this->load($id);
    $reason = trim($reason);
    if ($record === NULL || $reason === '') {
      throw new \InvalidArgumentException('An existing script and a reason are required.');
    }
    $this->database->update('cppi_script')
      ->fields([
        'status' => $status->value,
        'justification' => $reason,
        'authorized_by' => (int) $account->id(),
        'authorized_at' => $this->time->getCurrentTime(),
        'authorized_hash' => NULL,
      ])
      ->condition('id', $id)
      ->execute();
    $this->state->set(self::REVIEWED_STATE, TRUE);
    $arguments = ['@script' => $record->label(), '@reason' => $reason];
    $this->eventLog->log($event, $event === 'revoked'
      ? new TranslatableMarkup('The authorization of @script was revoked. Reason: @reason', $arguments)
      : new TranslatableMarkup('@script was rejected. Reason: @reason', $arguments), [
        'script_id' => $id,
        'uid' => (int) $account->id(),
        'data' => [
          'previous_status' => $record->status->value,
          'hash' => $record->currentHash,
          'reason' => $reason,
          'account_name' => $account->getAccountName(),
        ],
      ]);
    $this->invalidate();
  }

  /**
   * Counts the unreviewed external scripts with a query string of a page.
   *
   * @param string $page_id
   *   The page ID.
   */
  protected function countPendingExternal(string $page_id): int {
    $query = $this->database->select('cppi_script', 's');
    $query->innerJoin('cppi_script_page', 'p', '[p].[script_id] = [s].[id]');
    $query
      ->condition('p.page_id', $page_id)
      ->condition('s.type', ScriptType::External->value)
      ->condition('s.identifier', '%' . $this->database->escapeLike('?') . '%', 'LIKE')
      ->condition('s.status', ScriptStatus::Pending->value);
    return (int) Query::run($query->countQuery())->fetchField();
  }

  /**
   * Counts unreviewed inline scripts seen on a page.
   *
   * @param string $page_id
   *   The page ID.
   */
  protected function countPendingInline(string $page_id): int {
    $query = $this->database->select('cppi_script', 's');
    $query->innerJoin('cppi_script_page', 'p', '[p].[script_id] = [s].[id]');
    $query
      ->condition('p.page_id', $page_id)
      ->condition('s.type', ScriptType::Inline->value)
      ->condition('s.status', ScriptStatus::Pending->value);
    return (int) Query::run($query->countQuery())->fetchField();
  }

  /**
   * Reads a module setting.
   *
   * @param string $key
   *   The setting key.
   */
  protected function settings(string $key): mixed {
    return $this->configFactory->get('commerce_payment_page_integrity.settings')->get($key);
  }

  /**
   * Invalidates everything derived from the inventory.
   */
  protected function invalidate(): void {
    $this->map = NULL;
    $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
  }

}
