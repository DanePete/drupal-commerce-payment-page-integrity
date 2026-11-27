<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Form;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Inventory\ContentChangedException;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\Component\Serialization\Json;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\Tableselect;

/**
 * Authorizes or rejects several local files of the inventory at once.
 *
 * Local files come from the site's own codebase, so a first rollout or a
 * release can be reviewed in one pass. Inline and external scripts are left
 * to their own page: an inline script is where an injection shows up, and an
 * external one needs a monitoring choice. Each file is decided for the
 * content the reviewer's page listed; one that changed since is refused.
 */
class ScriptBulkForm extends FormBase {

  use AutowireTrait;

  /**
   * Constructs a ScriptBulkForm.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected ScriptInventory $inventory,
    protected AdminFormatter $formatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_script_bulk';
  }

  /**
   * Whether a record can be decided from the list.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord $record
   *   The item.
   */
  public static function selectable(ScriptRecord $record): bool {
    return $record->type === ScriptType::File;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $table
   *   The list's table: #caption, #header and #empty.
   * @param array<int, array<int, mixed>> $rows
   *   The rows, keyed by script ID.
   * @param array<int, \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord> $records
   *   The listed items, keyed by script ID.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, array $table = [], array $rows = [], array $records = []): array {
    $shown = [];
    $options = [];
    foreach ($rows as $id => $row) {
      $options[$id] = $row;
      if (isset($records[$id]) && self::selectable($records[$id])) {
        $shown[$id] = (string) $records[$id]->currentHash;
      }
    }
    if ($shown) {
      $form['decision'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Decide the selected local files'),
        '#description' => $this->t('Local files come from your own codebase, so they can be reviewed together. Inline and external scripts are decided on their own page.'),
        '#description_display' => 'before',
      ];
      $form['decision']['justification'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Justification'),
        '#description' => $this->t('Recorded for each selected file as its PCI DSS 6.4.3 justification: its purpose, who provides it, and how its integrity is assured.'),
        '#rows' => 2,
      ];
      $form['decision']['actions'] = ['#type' => 'actions'];
      $form['decision']['actions']['authorize'] = [
        '#type' => 'submit',
        '#value' => $this->t('Authorize selected'),
        '#name' => 'authorize',
        '#button_type' => 'primary',
      ];
      $form['decision']['actions']['reject'] = [
        '#type' => 'submit',
        '#value' => $this->t('Reject selected'),
        '#name' => 'reject',
      ];
      // What the reviewer's page listed; a default value, so that the
      // submission carries it rather than the content at submission time.
      $form['shown'] = [
        '#type' => 'hidden',
        '#default_value' => Json::encode($shown),
      ];
    }
    $form['list'] = $this->formatter->scrollable([
      '#type' => 'tableselect',
      '#caption' => $table['#caption'] ?? NULL,
      '#header' => $table['#header'] ?? [],
      '#options' => $options,
      '#empty' => $table['#empty'] ?? '',
      '#js_select' => (bool) $shown,
      '#attributes' => ['class' => ['cppi-table']],
      // Tableselect only creates a row's checkbox when the row has no child
      // yet, so rows are disabled after it has built them.
      '#process' => [[Tableselect::class, 'processTableselect'], [self::class, 'disableRows']],
      '#selectable' => array_keys($shown),
    ]);
    return $form;
  }

  /**
   * Disables the checkboxes of rows that cannot be decided from the list.
   *
   * @param array<string, mixed> $element
   *   The tableselect element, after Tableselect::processTableselect().
   *
   * @return array<string, mixed>
   *   The element.
   */
  public static function disableRows(array $element): array {
    $selectable = array_map('strval', (array) ($element['#selectable'] ?? []));
    foreach (array_keys((array) ($element['#options'] ?? [])) as $id) {
      if (isset($element[$id]) && !in_array((string) $id, $selectable, TRUE)) {
        $element[$id]['#disabled'] = TRUE;
      }
    }
    return $element;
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
    if (!$this->currentUser()->hasPermission('authorize payment page scripts')) {
      $form_state->setErrorByName('', $this->t('You do not have permission to authorize payment page scripts.'));
      return;
    }
    if (!$this->selected($form_state)) {
      $form_state->setErrorByName('table', $this->t('Select at least one local file.'));
    }
    if (mb_strlen(trim((string) $form_state->getValue('justification'))) < 10) {
      $form_state->setErrorByName('justification', $this->t('Write a justification of at least 10 characters.'));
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
    $justification = trim((string) $form_state->getValue('justification'));
    $account = $this->currentUser();
    $shown = Json::decode((string) $form_state->getValue('shown'));
    $shown = is_array($shown) ? $shown : [];
    $authorize = ($form_state->getTriggeringElement()['#name'] ?? '') === 'authorize';
    $done = $changed = $unchanged = 0;
    foreach ($this->selected($form_state) as $id) {
      $record = $this->inventory->load($id);
      // Only what the page listed as a local file is decided here.
      if ($record === NULL || !self::selectable($record) || !array_key_exists((string) $id, $shown)) {
        continue;
      }
      if (!$authorize) {
        if ($record->status !== ScriptStatus::Rejected) {
          $this->inventory->reject($id, $justification, $account);
          $done++;
        }
        else {
          $unchanged++;
        }
        continue;
      }
      if ($record->status === ScriptStatus::Authorized && !$record->isChanged() && !$record->needsConfirmation()) {
        $unchanged++;
        continue;
      }
      $expected = (string) $shown[(string) $id];
      try {
        $this->inventory->authorize($id, $justification, $account, [
          'expected_hash' => $expected !== '' ? $expected : NULL,
          'via' => 'list',
        ]);
        $done++;
      }
      catch (ContentChangedException) {
        $changed++;
      }
    }
    if ($done) {
      $this->messenger()->addStatus($authorize
        ? $this->formatPlural($done, 'One local file is authorized.', '@count local files are authorized.')
        : $this->formatPlural($done, 'One local file is rejected. Under an enforced policy browsers will not run it.', '@count local files are rejected. Under an enforced policy browsers will not run them.'));
    }
    if ($unchanged) {
      $this->messenger()->addStatus($authorize
        ? $this->formatPlural($unchanged, 'One selected file was already authorized and is unchanged.', '@count selected files were already authorized and are unchanged.')
        : $this->formatPlural($unchanged, 'One selected file was already rejected.', '@count selected files were already rejected.'));
    }
    if ($changed) {
      $this->messenger()->addError($this->formatPlural($changed, 'One file changed after this list was shown, so it was not authorized. Review it again.', '@count files changed after this list was shown, so they were not authorized. Review them again.'));
    }
  }

  /**
   * Returns the selected script IDs.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return list<int>
   *   Script IDs.
   */
  protected function selected(FormStateInterface $form_state): array {
    $value = $form_state->getValue('table');
    return is_array($value) ? array_values(array_map('intval', array_keys(array_filter($value)))) : [];
  }

}
