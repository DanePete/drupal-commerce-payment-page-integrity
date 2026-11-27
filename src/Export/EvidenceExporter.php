<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Export;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_payment_page_integrity\Report\ViolationRecorder;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\State\StateInterface;

/**
 * Produces the evidence an assessor asks for under 6.4.3 and 11.6.1.
 *
 * Each dataset is a generator of flat rows, so CSV and JSON exports stream
 * without loading whole tables into memory: the script inventory with its
 * justifications and authorizations (who and when), the change history, the
 * alerts with their responses, the violation reports, and the payment pages
 * with their header baselines and last check.
 */
class EvidenceExporter {

  /**
   * The datasets, in export order.
   */
  public const array DATASETS = ['inventory', 'history', 'alerts', 'violations', 'pages'];

  /**
   * User names already looked up, keyed by user ID.
   *
   * @var array<int, string>
   */
  protected array $names = [0 => 'system'];

  /**
   * Constructs an EvidenceExporter.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\Report\ViolationRecorder $violationRecorder
   *   The violation recorder.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\PageRepository $pages
   *   The page repository.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The payment page resolver.
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Extension\ModuleExtensionList $moduleList
   *   The module list, for the module version.
   */
  public function __construct(
    protected ScriptInventory $inventory,
    protected EventLog $eventLog,
    protected AlertManager $alertManager,
    protected ViolationRecorder $violationRecorder,
    protected PageRepository $pages,
    protected SensitivePageResolver $pageResolver,
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * Returns the rows of a dataset.
   *
   * @param string $dataset
   *   One of DATASETS.
   *
   * @return \Generator<array<string, scalar|null>>
   *   Flat rows; every row of a dataset has the same keys.
   */
  public function rows(string $dataset): \Generator {
    yield from match ($dataset) {
      'inventory' => $this->inventoryRows(),
      'history' => $this->historyRows(),
      'alerts' => $this->alertRows(),
      'violations' => $this->violationRows(),
      'pages' => $this->pageRows(),
      default => throw new \InvalidArgumentException('Unknown dataset.'),
    };
  }

  /**
   * Returns the column names of a dataset.
   *
   * @param string $dataset
   *   One of DATASETS.
   *
   * @return list<string>
   *   Column names.
   */
  public function columns(string $dataset): array {
    return match ($dataset) {
      'inventory' => [
        'id',
        'type',
        'identifier',
        'status',
        'justification',
        'decided_by_uid',
        'decided_by',
        'decided_at',
        'authorized_hash',
        'current_hash',
        'content_changed',
        'integrity_method',
        'monitoring',
        'pinned_sri',
        'libraries',
        'pages',
        'first_seen',
        'last_seen',
        'discovered_via',
        'excerpt',
      ],
      'history' => ['id', 'time', 'type', 'uid', 'user', 'script_id', 'page_id', 'alert_id', 'message', 'data', 'chain'],
      'alerts' => [
        'id',
        'created',
        'updated',
        'type',
        'severity',
        'status',
        'summary',
        'page_id',
        'script_id',
        'occurrences',
        'emailed',
        'responded_by_uid',
        'responded_by',
        'responded_at',
        'response_note',
        'condition_cleared_at',
        'condition_cleared_note',
        'details',
      ],
      'violations' => [
        'id',
        'page_id',
        'directive',
        'blocked',
        'source_file',
        'line',
        'column',
        'disposition',
        'sample',
        'document_path',
        'browser_noise',
        'first_seen',
        'last_seen',
        'occurrences',
      ],
      'pages' => [
        'page_id',
        'label',
        'checked_by_schedule',
        'not_checked_because',
        'baseline_reviewed',
        'baseline_by_uid',
        'baseline_by',
        'baseline_at',
        'baseline_headers',
        'last_check_at',
        'last_check_status',
        'last_check_http',
        'last_check_message',
        'last_headers',
      ],
      default => throw new \InvalidArgumentException('Unknown dataset.'),
    };
  }

  /**
   * Returns a summary of the configuration the evidence was produced under.
   *
   * @return array<string, mixed>
   *   The summary.
   */
  public function context(): array {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $info = $this->moduleList->getExtensionInfo('commerce_payment_page_integrity');
    return [
      'generated_at' => $this->iso($this->time->getCurrentTime()),
      'generator' => 'commerce_payment_page_integrity ' . ($info['version'] ?? 'dev'),
      'policy_mode' => $settings->get('mode'),
      'strict_dynamic' => (bool) $settings->get('policy.strict_dynamic'),
      'local_sri' => (bool) $settings->get('policy.local_sri'),
      'changed_script_action' => $settings->get('policy.changed_script_action'),
      'check_enabled' => (bool) $settings->get('monitor.enabled'),
      'check_interval_seconds' => (int) $settings->get('monitor.interval'),
      'targeted_risk_analysis' => (string) $settings->get('monitor.risk_analysis_reference'),
      'monitored_headers' => array_values((array) $settings->get('monitor.headers')),
      'last_check' => $this->state->get(IntegrityCheck::STATE_LAST),
      'last_successful_check' => $this->iso((int) $this->state->get(IntegrityCheck::STATE_LAST_SUCCESS, 0)),
      'payment_pages' => array_keys($this->pageResolver->all()),
      // Whether the history is as it was written: any row changed, removed or
      // inserted since breaks the chain from that row on.
      'history_chain' => $this->eventLog->verify(),
    ];
  }

  /**
   * Inventory rows.
   *
   * @return \Generator<array<string, scalar|null>>
   *   Rows.
   */
  protected function inventoryRows(): \Generator {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    foreach ($this->inventory->iterate() as $record) {
      $pages = array_column($this->inventory->pagesFor($record->id), 'page_id');
      $method = match ($record->type) {
        ScriptType::Inline => 'CSP hash-source (content pinned by hash)',
        ScriptType::File => 'CSP nonce' . ($settings->get('policy.local_sri') ? ' + Subresource Integrity pinned to the authorized hash' : '') . '; on-disk and served hash compared by the scheduled check',
        ScriptType::External => 'CSP nonce + host source' . ($record->sriHash ? ' + pinned Subresource Integrity' : '') . ($record->monitoring === 'hash' ? '; content hash compared by the scheduled check' : '; source monitored, content updated by the vendor'),
      };
      yield [
        'id' => $record->id,
        'type' => $record->type->value,
        'identifier' => $record->identifier,
        'status' => $record->status->value,
        'justification' => $record->justification,
        'decided_by_uid' => $record->authorizedBy,
        'decided_by' => $record->authorizedBy ? $this->name($record->authorizedBy) : '',
        'decided_at' => $this->iso($record->authorizedAt),
        'authorized_hash' => $record->authorizedHash,
        'current_hash' => $record->currentHash,
        'content_changed' => $record->isChanged(),
        'integrity_method' => $method,
        'monitoring' => $record->monitoring,
        'pinned_sri' => $record->sriHash,
        'libraries' => implode('; ', $record->libraries),
        'pages' => implode('; ', $pages),
        'first_seen' => $this->iso($record->firstSeen),
        'last_seen' => $this->iso($record->lastSeen),
        'discovered_via' => $record->discoveredVia,
        'excerpt' => $record->excerpt,
      ];
    }
  }

  /**
   * History rows.
   *
   * @return \Generator<array<string, scalar|null>>
   *   Rows.
   */
  protected function historyRows(): \Generator {
    foreach ($this->eventLog->iterate() as $row) {
      yield [
        'id' => (int) $row['id'],
        'time' => $this->iso((int) $row['created']),
        'type' => (string) $row['type'],
        'uid' => (int) $row['uid'],
        // The name recorded with the decision, not today's: a renamed or
        // deleted account must not change who the evidence says decided.
        'user' => is_string($row['data']['account_name'] ?? NULL) && $row['data']['account_name'] !== '' ? $row['data']['account_name'] : $this->name((int) $row['uid']),
        'script_id' => $row['script_id'] !== NULL ? (int) $row['script_id'] : NULL,
        'page_id' => $row['page_id'],
        'alert_id' => $row['alert_id'] !== NULL ? (int) $row['alert_id'] : NULL,
        'message' => (string) $row['message'],
        'data' => Json::encode($row['data']),
        'chain' => (string) ($row['chain'] ?? ''),
      ];
    }
  }

  /**
   * Alert rows.
   *
   * @return \Generator<array<string, scalar|null>>
   *   Rows.
   */
  protected function alertRows(): \Generator {
    foreach ($this->chunks('cppi_alert') as $row) {
      yield [
        'id' => (int) $row['id'],
        'created' => $this->iso((int) $row['created']),
        'updated' => $this->iso((int) $row['updated']),
        'type' => (string) $row['type'],
        'severity' => (string) $row['severity'],
        'status' => (string) $row['status'],
        'summary' => (string) $row['summary'],
        'page_id' => $row['page_id'],
        'script_id' => $row['script_id'] !== NULL ? (int) $row['script_id'] : NULL,
        'occurrences' => (int) $row['occurrences'],
        'emailed' => (bool) $row['notified'],
        'responded_by_uid' => (int) $row['responded_by'],
        'responded_by' => (int) $row['responded_by'] ? $this->name((int) $row['responded_by']) : ((int) $row['responded_at'] ? 'system' : ''),
        'responded_at' => $this->iso((int) $row['responded_at']),
        'response_note' => (string) $row['response_note'],
        'condition_cleared_at' => $this->iso((int) ($row['cleared_at'] ?? 0)),
        'condition_cleared_note' => (string) ($row['cleared_note'] ?? ''),
        'details' => (string) $row['details'],
      ];
    }
  }

  /**
   * Violation rows.
   *
   * @return \Generator<array<string, scalar|null>>
   *   Rows.
   */
  protected function violationRows(): \Generator {
    foreach ($this->chunks('cppi_violation') as $row) {
      yield [
        'id' => (int) $row['id'],
        'page_id' => (string) $row['page_id'],
        'directive' => (string) $row['directive'],
        'blocked' => (string) $row['blocked'],
        'source_file' => (string) $row['source_file'],
        'line' => (int) $row['line'],
        'column' => (int) $row['column_number'],
        'disposition' => (string) $row['disposition'],
        'sample' => (string) $row['sample'],
        'document_path' => (string) $row['document_path'],
        'browser_noise' => (bool) $row['noise'],
        'first_seen' => $this->iso((int) $row['first_seen']),
        'last_seen' => $this->iso((int) $row['last_seen']),
        'occurrences' => (int) $row['occurrences'],
      ];
    }
  }

  /**
   * Page rows.
   *
   * @return \Generator<array<string, scalar|null>>
   *   Rows.
   */
  protected function pageRows(): \Generator {
    $states = $this->pages->loadAll();
    $pages = $this->pageResolver->all();
    foreach (array_unique(array_merge(array_keys($pages), array_keys($states))) as $page_id) {
      $page = $pages[$page_id] ?? NULL;
      $state = $states[$page_id] ?? NULL;
      yield [
        'page_id' => $page_id,
        'label' => $page->label ?? ($state['label'] ?? ''),
        'checked_by_schedule' => $page->probeable ?? FALSE,
        'not_checked_because' => $page === NULL ? 'No longer a payment page.' : $page->probeNote,
        'baseline_reviewed' => $state !== NULL && $state['baseline_headers'] !== NULL && $state['baseline_by'] > 0,
        'baseline_by_uid' => $state['baseline_by'] ?? 0,
        'baseline_by' => !empty($state['baseline_by']) ? $this->name($state['baseline_by']) : ($state !== NULL && $state['baseline_headers'] !== NULL ? 'system (unreviewed)' : ''),
        'baseline_at' => $this->iso($state['baseline_at'] ?? 0),
        'baseline_headers' => $state !== NULL ? Json::encode($state['baseline_headers']) : '',
        'last_check_at' => $this->iso($state['last_check_at'] ?? 0),
        'last_check_status' => $state['last_check_status'] ?? '',
        'last_check_http' => $state['last_check_http'] ?? 0,
        'last_check_message' => $state['last_check_message'] ?? '',
        'last_headers' => $state !== NULL ? Json::encode($state['last_headers']) : '',
      ];
    }
  }

  /**
   * Iterates a table in ID order, in chunks.
   *
   * @param string $table
   *   The table.
   *
   * @return \Generator<array<string, mixed>>
   *   Rows.
   */
  protected function chunks(string $table): \Generator {
    $last = 0;
    do {
      $rows = Query::run($this->database->select($table, 't')->fields('t')->condition('t.id', $last, '>')->orderBy('t.id')->range(0, 500))->fetchAll(FetchAs::Associative);
      foreach ($rows as $row) {
        $last = (int) $row['id'];
        yield $row;
      }
    } while (count($rows) === 500);
  }

  /**
   * Formats a timestamp as ISO 8601 in UTC, or '' for 0.
   *
   * @param int $timestamp
   *   The timestamp.
   */
  protected function iso(int $timestamp): string {
    return $timestamp > 0 ? gmdate('Y-m-d\TH:i:s\Z', $timestamp) : '';
  }

  /**
   * Returns a user's account name, for attribution.
   *
   * @param int $uid
   *   The user ID.
   */
  protected function name(int $uid): string {
    if (!isset($this->names[$uid])) {
      $account = $this->entityTypeManager->getStorage('user')->load($uid);
      $this->names[$uid] = $account ? (string) $account->getAccountName() : sprintf('deleted user %d', $uid);
    }
    return $this->names[$uid];
  }

}
