<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Controller;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Form\ListFilterForm;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Url;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists the change history.
 */
class HistoryController extends ControllerBase {

  use AutowireTrait;

  /**
   * Event types offered as filters.
   */
  private const array TYPES = [
    'authorized',
    'rejected',
    'revoked',
    'added',
    'discovered',
    'content_changed',
    'script_removed',
    'baseline_accepted',
    'baseline_recorded',
    'mode_changed',
    'alert_raised',
    'alert_acknowledged',
    'alert_resolved',
    'alert_cleared',
    'settings_changed',
    'check_run',
    'evidence_exported',
  ];

  /**
   * Constructs a HistoryController.
   *
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected EventLog $eventLog,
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
    $type = (string) $request->query->get('type', '');
    $type = in_array($type, self::TYPES, TRUE) ? $type : '';
    $build['filters'] = $this->formBuilder()->getForm(ListFilterForm::class, 'commerce_payment_page_integrity.history', [
      'type' => [
        'label' => $this->t('Event'),
        'options' => array_combine(self::TYPES, array_map($this->formatter->eventType(...), self::TYPES)),
      ],
    ], ['type' => $type]);

    $rows = [];
    foreach ($this->eventLog->load(array_filter(['type' => $type]), 50, TRUE) as $event) {
      $links = [];
      if (!empty($event['script_id'])) {
        $links[] = [
          '#type' => 'link',
          '#title' => $this->t('Script @id', ['@id' => $event['script_id']]),
          '#url' => Url::fromRoute('commerce_payment_page_integrity.script', [
            'script_id' => (int) $event['script_id'],
          ]),
          '#suffix' => ' ',
        ];
      }
      if (!empty($event['alert_id'])) {
        $links[] = [
          '#type' => 'link',
          '#title' => $this->t('Alert @id', ['@id' => $event['alert_id']]),
          '#url' => Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => (int) $event['alert_id']]),
        ];
      }
      $rows[] = [
        ['data' => $this->formatter->time((int) $event['created']), 'class' => ['cppi-nowrap']],
        $this->formatter->eventType((string) $event['type']),
        ['data' => $this->formatter->user((int) $event['uid'])],
        [
          'data' => StoredMessage::build($event['message_template'] ?? NULL, (string) $event['message']),
          'class' => ['cppi-break'],
        ],
        ['data' => $links],
      ];
    }
    $build['table'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Change history'),
      '#header' => [$this->t('When'), $this->t('Event'), $this->t('By'), $this->t('Details'), $this->t('Related')],
      '#rows' => $rows,
      '#empty' => $this->t('No history yet.'),
      '#attributes' => ['class' => ['cppi-table']],
    ]);
    $build['pager'] = ['#type' => 'pager'];
    $build['#attached']['library'][] = 'commerce_payment_page_integrity/admin';
    $build['#cache'] = [
      'contexts' => ['url.query_args', 'user.permissions'],
      'tags' => [EventLog::CACHE_TAG],
    ];
    return $build;
  }

}
