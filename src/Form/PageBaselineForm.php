<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Form;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Monitor\HeaderSnapshot;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows a payment page's last check and accepts its header baseline.
 */
class PageBaselineForm extends FormBase {

  use AutowireTrait;

  /**
   * Constructs a PageBaselineForm.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\PageRepository $pages
   *   The page repository.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   */
  public function __construct(
    protected SensitivePageResolver $pageResolver,
    protected PageRepository $pages,
    protected ScriptInventory $inventory,
    protected AdminFormatter $formatter,
    protected AlertManager $alertManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_page_baseline';
  }

  /**
   * Title callback.
   *
   * @param string $page_id
   *   The page ID from the route.
   */
  public function title(string $page_id): TranslatableMarkup {
    return $this->t('Payment page: @label', ['@label' => $this->formatter->page($page_id)]);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string|null $page_id
   *   The page ID from the route.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $page_id = NULL): array {
    $page = $page_id !== NULL ? $this->pageResolver->get($page_id) : NULL;
    $state = $page_id !== NULL ? $this->pages->load($page_id) : NULL;
    if ($page === NULL && $state === NULL) {
      throw new NotFoundHttpException();
    }
    $form_state->set('page_id', $page_id);
    $form['#attached']['library'][] = 'commerce_payment_page_integrity/admin';
    $form['#cache'] = [
      'tags' => array_merge([PageRepository::CACHE_TAG, ScriptInventory::CACHE_TAG], $this->pageResolver->cacheTags()),
      'contexts' => ['user.permissions'],
    ];

    $summary = [
      [$this->t('Page ID'), ['data' => ['#plain_text' => (string) $page_id]]],
      [
        $this->t('Checked by the schedule'),
        $page?->probeable ? $this->t('Yes') : ['data' => ['#plain_text' => $page->probeNote ?? (string) $this->t('No longer a payment page.')]],
      ],
      [$this->t('Last check'), $this->formatter->time($state['last_check_at'] ?? 0)],
      [
        $this->t('Result'),
        // A clean check's message only repeats its result.
        ($state['last_check_message'] ?? '') !== '' && ($state['last_check_status'] ?? '') !== 'ok'
          ? $this->t('@result: @message', [
            '@result' => $this->formatter->checkResult($state['last_check_status'] ?? NULL),
            '@message' => StoredMessage::text($state['last_check_template'] ?? NULL, $state['last_check_message']),
          ])
          : $this->formatter->checkResult($state['last_check_status'] ?? NULL),
      ],
      [$this->t('Header baseline'), $this->baselineState($state)],
    ];
    $form['summary'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Monitoring'),
      '#header' => [$this->t('Field'), $this->t('Value')],
      '#rows' => $summary,
      '#attributes' => ['class' => ['cppi-table']],
    ]);

    $baseline = $state['baseline_headers'] ?? NULL;
    $current = $state['last_headers'] ?? [];
    $baseline ??= [];
    $differences = array_column(HeaderSnapshot::diff($baseline, $current), 'header');
    $rows = [];
    foreach (array_unique(array_merge(array_keys($baseline), array_keys($current))) as $header) {
      $rows[] = [
        $header,
        ['data' => $this->formatter->code(implode("\n", $baseline[$header] ?? [])), 'class' => ['cppi-break']],
        ['data' => $this->formatter->code(implode("\n", $current[$header] ?? [])), 'class' => ['cppi-break']],
        in_array($header, $differences, TRUE) ? $this->t('Differs') : $this->t('Same'),
      ];
    }
    $form['headers'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Security-impacting headers (nonces masked, cookie values never stored)'),
      '#header' => [$this->t('Header'), $this->t('Baseline'), $this->t('Last received'), $this->t('Comparison')],
      '#rows' => $rows,
      '#empty' => $this->t('No monitored headers recorded yet.'),
      '#attributes' => ['class' => ['cppi-table']],
    ]);

    $script_rows = [];
    $records = $this->inventory->loadMultipleByKeys(array_keys($state['last_scripts'] ?? []));
    foreach ($records as $record) {
      $script_rows[] = [
        [
          'data' => [
            '#type' => 'link',
            '#title' => $record->label(),
            '#url' => Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $record->id]),
            '#attributes' => ['dir' => 'ltr'],
          ],
          'class' => ['cppi-break'],
        ],
        $record->type->label(),
        $record->status->label(),
      ];
    }
    $form['scripts'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Scripts at the last check'),
      '#header' => [$this->t('Script'), $this->t('Type'), $this->t('Status')],
      '#rows' => $script_rows,
      '#empty' => !empty($state['last_check_at']) ? $this->t('No scripts were found at the last check.') : $this->t('Not checked yet.'),
    ]);

    if ($this->currentUser()->hasPermission('administer payment page integrity') && $current) {
      $form['accept'] = [
        '#type' => 'details',
        '#title' => $this->t('Accept the last received headers as the baseline'),
        '#open' => $differences !== [] || ($state['baseline_by'] ?? 0) === 0,
        'help' => [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('Do this after reviewing them. Later checks alert on any difference from the baseline.'),
        ],
        // The acceptance covers the headers shown here, not whatever a check
        // stores between showing them and the click.
        'reviewed' => [
          '#type' => 'hidden',
          '#default_value' => self::fingerprint($current),
          '#parents' => ['reviewed'],
        ],
        'actions' => [
          '#type' => 'actions',
          'submit' => ['#type' => 'submit', '#value' => $this->t('Accept as baseline'), '#button_type' => 'primary'],
        ],
      ];
    }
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
    if (!$this->currentUser()->hasPermission('administer payment page integrity')) {
      $form_state->setErrorByName('', $this->t('You do not have permission to accept baselines.'));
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
    $page_id = (string) $form_state->get('page_id');
    $state = $this->pages->load($page_id);
    if ($state === NULL) {
      return;
    }
    if (!hash_equals(self::fingerprint($state['last_headers']), (string) $form_state->getValue('reviewed'))) {
      $this->messenger()->addError($this->t('A check received different headers while you were reviewing them, so nothing was accepted. Review the headers below and accept again.'));
      return;
    }
    $this->pages->setBaseline($page_id, $state['label'], $state['last_headers'], $this->currentUser());
    // Accepting is the response to the alerts about this baseline.
    $this->alertManager->resolveOpen('baseline_unreviewed', $page_id, $this->t('The baseline was accepted.'), $this->currentUser());
    $this->messenger()->addStatus($this->t('The headers last received are the baseline now.'));
  }

  /**
   * Returns a fingerprint of a header snapshot.
   *
   * @param array<string, list<string>> $headers
   *   The normalized headers.
   */
  protected static function fingerprint(array $headers): string {
    return hash('sha256', (string) json_encode($headers));
  }

  /**
   * Describes the baseline state.
   *
   * @param array<string, mixed>|null $state
   *   The page state.
   */
  protected function baselineState(?array $state): TranslatableMarkup {
    if ($state === NULL || $state['baseline_headers'] === NULL) {
      return $this->t('None yet; the first check records one.');
    }
    if ((int) $state['baseline_by'] === 0) {
      return $this->t('Recorded by the first check on @date, not yet reviewed', ['@date' => $this->formatter->time((int) $state['baseline_at'])]);
    }
    return $this->t('Accepted on @date', ['@date' => $this->formatter->time((int) $state['baseline_at'])]);
  }

}
