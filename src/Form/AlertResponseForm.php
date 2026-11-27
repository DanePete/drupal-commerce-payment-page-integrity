<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Form;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows an alert and records the response to it (PCI DSS 12.10.5).
 */
class AlertResponseForm extends FormBase {

  use AutowireTrait;

  /**
   * Constructs an AlertResponseForm.
   *
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected AlertManager $alertManager,
    protected EventLog $eventLog,
    protected AdminFormatter $formatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_alert_response';
  }

  /**
   * Title callback.
   *
   * @param int|string $alert_id
   *   The alert ID from the route.
   */
  public function title(int|string $alert_id): TranslatableMarkup {
    return $this->t('Alert @id', ['@id' => (int) $alert_id]);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param int|string|null $alert_id
   *   The alert ID from the route.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string|null $alert_id = NULL): array {
    $alert = $this->alertManager->load((int) $alert_id);
    if ($alert === NULL) {
      throw new NotFoundHttpException();
    }
    $form_state->set('alert_id', (int) $alert['id']);
    $form['#attached']['library'][] = 'commerce_payment_page_integrity/admin';
    $form['#cache'] = ['tags' => [AlertManager::CACHE_TAG, EventLog::CACHE_TAG], 'contexts' => ['user.permissions']];

    $rows = [
      [$this->t('Severity'), $this->formatter->severity((string) $alert['severity'])],
      [$this->t('Status'), $this->formatter->alertStatus((string) $alert['status'])],
      [
        $this->t('Summary'),
        [
          'data' => StoredMessage::build($alert['summary_template'] ?? NULL, (string) $alert['summary']),
          'class' => ['cppi-break'],
        ],
      ],
      [$this->t('Type'), $this->formatter->alertType((string) $alert['type'])],
      [$this->t('Page'), $this->formatter->page($alert['page_id'])],
      [$this->t('First raised'), $this->formatter->time((int) $alert['created'])],
      [$this->t('Last occurrence'), $this->formatter->time((int) $alert['updated'])],
      [$this->t('Occurrences'), (int) $alert['occurrences']],
      [
        $this->t('Emailed'),
        $alert['notified'] ? $this->t('Yes') : $this->t('Not yet (held back by the hourly limit or below the email severity)'),
      ],
    ];
    if ($alert['script_id'] !== NULL) {
      $rows[] = [$this->t('Script'), [
        'data' => [
          '#type' => 'link',
          '#title' => $this->t('View the script'),
          '#url' => Url::fromRoute('commerce_payment_page_integrity.script', [
            'script_id' => (int) $alert['script_id'],
          ]),
        ],
      ],
      ];
    }
    if ((int) ($alert['cleared_at'] ?? 0) > 0) {
      $rows[] = [
        $this->t('Condition cleared'),
        [
          'data' => [
            'when' => [
              '#markup' => $this->t('@when:', ['@when' => $this->formatter->time((int) $alert['cleared_at'])]),
              '#suffix' => ' ',
            ],
            'note' => StoredMessage::build($alert['cleared_note_template'] ?? NULL, (string) $alert['cleared_note']),
            'advice' => [
              '#markup' => $this->t('The alert stays open: find out why the condition happened, then resolve it.'),
              '#prefix' => ' ',
            ],
          ],
        ],
      ];
    }
    if ((int) $alert['responded_at'] > 0) {
      $rows[] = [$this->t('Last response'), ['data' => $this->formatter->user((int) $alert['responded_by'])]];
      $rows[] = [$this->t('Responded on'), $this->formatter->time((int) $alert['responded_at'])];
      $rows[] = [
        $this->t('Note'),
        ['data' => StoredMessage::build($alert['response_note_template'] ?? NULL, (string) $alert['response_note'])],
      ];
    }
    $form['details'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Alert'),
      '#header' => [$this->t('Field'), $this->t('Value')],
      '#rows' => $rows,
      '#attributes' => ['class' => ['cppi-table']],
    ]);
    if (!empty($alert['details'])) {
      $form['data'] = [
        '#type' => 'details',
        '#title' => $this->t('Technical details'),
        'content' => [
          '#type' => 'html_tag',
          '#tag' => 'pre',
          '#plain_text' => (string) json_encode($alert['details'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
          '#attributes' => ['class' => ['cppi-excerpt'], 'dir' => 'ltr'],
        ],
      ];
    }

    $can_respond = $this->currentUser()->hasPermission('respond to payment page integrity alerts');
    if ($can_respond && $alert['status'] !== 'resolved') {
      $form['note'] = [
        '#type' => 'textarea',
        '#title' => $this->t('What you found or did'),
        '#description' => $this->t('Recorded with your name and the time, as evidence of the response.'),
        '#required' => TRUE,
        '#rows' => 3,
      ];
      $form['actions'] = ['#type' => 'actions'];
      if ($alert['status'] === 'open') {
        $form['actions']['acknowledge'] = [
          '#type' => 'submit',
          '#value' => $this->t('Acknowledge'),
          '#name' => 'acknowledged',
        ];
      }
      $form['actions']['resolve'] = [
        '#type' => 'submit',
        '#value' => $this->t('Resolve'),
        '#name' => 'resolved',
        '#button_type' => 'primary',
      ];
    }

    $history = [];
    foreach ($this->eventLog->load(['alert_id' => (int) $alert['id']], 25) as $event) {
      $history[] = [
        ['data' => $this->formatter->time((int) $event['created']), 'class' => ['cppi-nowrap']],
        $this->formatter->eventType((string) $event['type']),
        ['data' => $this->formatter->user((int) $event['uid'])],
        [
          'data' => StoredMessage::build($event['message_template'] ?? NULL, (string) $event['message']),
          'class' => ['cppi-break'],
        ],
      ];
    }
    $form['history'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('History'),
      '#header' => [$this->t('When'), $this->t('Event'), $this->t('By'), $this->t('Details')],
      '#rows' => $history,
      '#empty' => $this->t('No history.'),
    ]);
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->currentUser()->hasPermission('respond to payment page integrity alerts')) {
      $form_state->setErrorByName('', $this->t('You do not have permission to respond to alerts.'));
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $status = (string) ($form_state->getTriggeringElement()['#name'] ?? '');
    if (!in_array($status, ['acknowledged', 'resolved'], TRUE)) {
      return;
    }
    $this->alertManager->respond((int) $form_state->get('alert_id'), $status, trim((string) $form_state->getValue('note')), $this->currentUser());
    $this->messenger()->addStatus($status === 'resolved' ? $this->t('The alert is resolved.') : $this->t('The alert is acknowledged.'));
  }

}
