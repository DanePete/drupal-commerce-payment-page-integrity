<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Controller;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Form\ListFilterForm;
use Drupal\commerce_payment_page_integrity\Form\ScriptBulkForm;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists the payment page script inventory.
 */
class ScriptListController extends ControllerBase {

  use AutowireTrait;

  /**
   * Constructs a ScriptListController.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected ScriptInventory $inventory,
    protected SensitivePageResolver $pageResolver,
    protected AdminFormatter $formatter,
  ) {}

  /**
   * Builds the list.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function list(Request $request): array {
    $statuses = [];
    foreach (ScriptStatus::cases() as $status) {
      $statuses[$status->value] = $status->label();
    }
    // Authorized scripts whose content no longer matches what was authorized
    // are what a reviewer looks for most, so they are a status of their own
    // here rather than a separate filter.
    $statuses['changed'] = $this->t('Changed since authorization');
    $types = [];
    foreach (ScriptType::cases() as $type) {
      $types[$type->value] = $type->label();
    }
    $pages = [];
    foreach ($this->pageResolver->all() as $page) {
      $pages[$page->id] = $page->label;
    }
    $status = (string) $request->query->get('status', '');
    $type = (string) $request->query->get('type', '');
    $page_id = (string) $request->query->get('page_id', '');
    $values = [
      'status' => isset($statuses[$status]) ? $status : '',
      'type' => isset($types[$type]) ? $type : '',
      'page_id' => isset($pages[$page_id]) ? $page_id : '',
    ];

    $build['filters'] = $this->formBuilder()->getForm(ListFilterForm::class, 'commerce_payment_page_integrity.scripts', [
      'status' => ['label' => $this->t('Status'), 'options' => $statuses],
      'type' => ['label' => $this->t('Type'), 'options' => $types],
      'page_id' => ['label' => $this->t('Seen on'), 'options' => $pages],
    ], $values);

    $records = $this->inventory->list(array_filter([
      'status' => $values['status'] === 'changed' ? '' : $values['status'],
      'changed' => $values['status'] === 'changed',
      'type' => $values['type'],
      'page_id' => $values['page_id'],
    ]));
    $page_counts = $this->inventory->pageCounts(array_map(static fn ($record): int => $record->id, $records));
    $rows = [];
    $listed = [];
    foreach ($records as $record) {
      $listed[$record->id] = $record;
      if ($record->isChanged()) {
        $content = $this->t('Changed since authorization');
      }
      elseif ($record->needsConfirmation()) {
        $content = $this->t('Downloaded; awaiting confirmation');
      }
      elseif ($record->currentHash === NULL) {
        $content = $this->t('Not downloaded yet');
      }
      elseif ($record->monitoring === 'origin') {
        $content = $this->t('Source monitored');
      }
      else {
        $content = $this->t('Unchanged');
      }
      $script = [
        'link' => [
          '#type' => 'link',
          '#title' => $record->label(),
          '#url' => Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $record->id]),
          '#attributes' => ['class' => ['cppi-break'], 'dir' => 'ltr'],
        ],
      ];
      // An inline script is named by its hash; the start of its (redacted)
      // content is what a reviewer recognizes it by.
      if ($record->type === ScriptType::Inline && $record->excerpt !== '') {
        $script['excerpt'] = [
          '#type' => 'html_tag',
          '#tag' => 'code',
          '#plain_text' => mb_substr(preg_replace('/\s+/', ' ', $record->excerpt) ?? '', 0, 120),
          '#attributes' => ['class' => ['cppi-excerpt-line'], 'dir' => 'ltr'],
        ];
      }
      $rows[$record->id] = [
        ['data' => $script, 'class' => ['cppi-break']],
        $record->type->label(),
        $record->status->label(),
        $content,
        $page_counts[$record->id] ?? 0,
        ['data' => $this->formatter->ago($record->lastSeen), 'class' => ['cppi-nowrap']],
      ];
    }
    $table = [
      '#caption' => $this->t('Scripts seen on payment pages'),
      '#header' => [
        $this->t('Script'),
        $this->t('Type'),
        $this->t('Status'),
        $this->t('Content'),
        $this->t('Pages'),
        $this->t('Last seen'),
      ],
      '#empty' => array_filter($values)
        ? $this->t('No scripts match these filters.')
        : $this->t('No scripts have been inventoried yet. Run the check, or wait for a customer to reach a payment page.'),
    ];
    // Reviewers decide local files from the list; everyone else reads it.
    $build['table'] = $this->currentUser()->hasPermission('authorize payment page scripts')
      ? $this->formBuilder()->getForm(ScriptBulkForm::class, $table, $rows, $listed)
      : $this->formatter->scrollable($table + [
        '#type' => 'table',
        '#rows' => array_values($rows),
        '#attributes' => ['class' => ['cppi-table']],
      ]);
    $build['pager'] = ['#type' => 'pager'];
    $build['#attached']['library'][] = 'commerce_payment_page_integrity/admin';
    $build['#cache'] = [
      'contexts' => ['url.query_args', 'user.permissions'],
      'tags' => array_merge([ScriptInventory::CACHE_TAG], $this->formatter->baseCacheTags(), $this->pageResolver->cacheTags()),
    ];
    return $build;
  }

}
