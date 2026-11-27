<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Controller;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Form\ListFilterForm;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Url;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists alerts.
 */
class AlertListController extends ControllerBase {

  use AutowireTrait;

  /**
   * Constructs an AlertListController.
   *
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected AlertManager $alertManager,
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
    $statuses = [
      'unresolved' => $this->t('Open or acknowledged'),
      'open' => $this->t('Open'),
      'acknowledged' => $this->t('Acknowledged'),
      'resolved' => $this->t('Resolved'),
    ];
    $severities = [];
    foreach (AlertSeverity::cases() as $severity) {
      $severities[$severity->value] = $severity->label();
    }
    $status = (string) $request->query->get('status', 'unresolved');
    $status = isset($statuses[$status]) ? $status : 'unresolved';
    $severity = (string) $request->query->get('severity', '');
    $severity = isset($severities[$severity]) ? $severity : '';

    $build['filters'] = $this->formBuilder()->getForm(ListFilterForm::class, 'commerce_payment_page_integrity.alerts', [
      'status' => ['label' => $this->t('Status'), 'options' => $statuses],
      'severity' => ['label' => $this->t('Severity'), 'options' => $severities],
    ], ['status' => $status, 'severity' => $severity]);

    $rows = [];
    foreach ($this->alertManager->list(array_filter(['status' => $status, 'severity' => $severity]), 50, TRUE) as $alert) {
      $rows[] = [
        [
          'data' => $this->formatter->severity((string) $alert['severity']),
          'class' => ['cppi-severity', 'cppi-severity--' . $alert['severity']],
        ],
        [
          'data' => [
            '#type' => 'link',
            '#title' => mb_strimwidth(StoredMessage::text($alert['summary_template'] ?? NULL, (string) $alert['summary']), 0, 200, '…'),
            '#url' => Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => (int) $alert['id']]),
          ],
          'class' => ['cppi-break'],
        ],
        $this->formatter->page($alert['page_id']),
        (int) $alert['occurrences'],
        ['data' => $this->formatter->ago((int) $alert['updated']), 'class' => ['cppi-nowrap']],
        (int) ($alert['cleared_at'] ?? 0) > 0 && $alert['status'] !== 'resolved'
          ? $this->t('@status, condition cleared', ['@status' => $this->formatter->alertStatus((string) $alert['status'])])
          : $this->formatter->alertStatus((string) $alert['status']),
      ];
    }
    $build['table'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Alerts'),
      '#header' => [
        $this->t('Severity'),
        $this->t('Summary'),
        $this->t('Page'),
        $this->t('Occurrences'),
        $this->t('Last occurrence'),
        $this->t('Status'),
      ],
      '#rows' => $rows,
      '#empty' => $status === 'unresolved' && $severity === '' ? $this->t('No unresolved alerts.') : $this->t('No alerts match these filters.'),
      '#attributes' => ['class' => ['cppi-table']],
    ]);
    $build['pager'] = ['#type' => 'pager'];
    $build['#attached']['library'][] = 'commerce_payment_page_integrity/admin';
    $build['#cache'] = [
      'contexts' => ['url.query_args', 'user.permissions'],
      'tags' => [AlertManager::CACHE_TAG],
      'max-age' => 300,
    ];
    return $build;
  }

}
