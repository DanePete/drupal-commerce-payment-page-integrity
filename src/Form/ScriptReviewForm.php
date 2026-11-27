<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Form;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Inventory\ContentChangedException;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows one inventory item and records the authorization decision.
 *
 * Anyone with the view permission sees the details and history; only users
 * with "authorize payment page scripts" get the decision controls, and the
 * submit handler checks that permission again. Every decision needs a written
 * justification, which PCI DSS 6.4.3 requires for every script.
 */
class ScriptReviewForm extends FormBase {

  use AutowireTrait;

  /**
   * Constructs a ScriptReviewForm.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected ScriptInventory $inventory,
    protected EventLog $eventLog,
    protected AdminFormatter $formatter,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_script_review';
  }

  /**
   * Title callback.
   *
   * @param int|string $script_id
   *   The item ID from the route.
   */
  public function title(int|string $script_id): TranslatableMarkup {
    $record = $this->inventory->load((int) $script_id);
    return $record
      ? $this->t('Script: @label', ['@label' => $record->shortLabel()])
      : $this->t('Script');
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param int|string|null $script_id
   *   The item ID from the route.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, int|string|null $script_id = NULL): array {
    $record = $this->inventory->load((int) $script_id);
    if ($record === NULL) {
      throw new NotFoundHttpException();
    }
    $form_state->set('script_id', $record->id);
    $form['#attached']['library'][] = 'commerce_payment_page_integrity/admin';
    $form['#cache'] = [
      'tags' => [ScriptInventory::CACHE_TAG, EventLog::CACHE_TAG],
      'contexts' => ['user.permissions'],
    ];

    $form['details'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Inventory record'),
      '#header' => [$this->t('Field'), $this->t('Value')],
      '#rows' => $this->detailRows($record),
      '#attributes' => ['class' => ['cppi-table']],
    ]);
    if ($record->type === ScriptType::File && !$record->libraries) {
      $form['not_in_library'] = [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#value' => $this->t("This file is not part of a Drupal library: a theme template, markup or a text format adds it to the page. Such a script never receives the policy's nonce, so an enforced policy blocks it even when it is authorized. Move it into a library to use it on payment pages."),
        '#attributes' => ['role' => 'status'],
        '#weight' => -10,
      ];
    }
    if ($record->type === ScriptType::Inline && $record->excerpt !== '') {
      $form['excerpt'] = [
        '#type' => 'details',
        '#title' => $this->t('Content excerpt (redacted)'),
        '#open' => TRUE,
        'content' => [
          '#type' => 'html_tag',
          '#tag' => 'pre',
          '#plain_text' => $record->excerpt,
          '#attributes' => ['class' => ['cppi-excerpt'], 'dir' => 'ltr'],
        ],
      ];
    }

    $page_rows = [];
    foreach ($this->inventory->pagesFor($record->id) as $sighting) {
      $page_rows[] = [
        $this->formatter->page($sighting['page_id']),
        $this->formatter->time($sighting['first_seen']),
        $this->formatter->time($sighting['last_seen']),
      ];
    }
    $form['pages'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Payment pages it was seen on'),
      '#header' => [$this->t('Page'), $this->t('First seen'), $this->t('Last seen')],
      '#rows' => $page_rows,
      '#empty' => $this->t('Not seen on a payment page (added by hand).'),
    ]);

    if ($this->currentUser()->hasPermission('authorize payment page scripts')) {
      $form['decision'] = [
        '#type' => 'details',
        '#title' => $record->isChanged() ? $this->t('Re-authorize or revoke') : $this->t('Decision'),
        '#open' => TRUE,
      ];
      if ($record->needsConfirmation()) {
        $form['decision']['unconfirmed'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('This script was authorized by its address before its content was ever downloaded. Review the version the check downloaded and authorize again to confirm it; changes are alerted on from then on.'),
          '#attributes' => ['role' => 'status'],
        ];
      }
      if ($record->isChanged()) {
        $form['decision']['changed'] = [
          '#type' => 'html_tag',
          '#tag' => 'p',
          '#value' => $this->t('The content changed after it was authorized. Find out why before you re-authorize it: compare the new version with the old one, or with what the vendor published.'),
          '#attributes' => ['role' => 'alert'],
        ];
      }
      $form['decision']['justification'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Justification'),
        '#description' => $this->t('Why the payment page needs this script, or why it is rejected or revoked: its business or technical purpose, who provides it, and how its integrity is assured. This text is part of the PCI DSS 6.4.3 evidence.'),
        '#default_value' => $record->justification,
        '#required' => TRUE,
        '#rows' => 4,
      ];
      if ($record->type === ScriptType::External) {
        $form['decision']['monitoring'] = [
          '#type' => 'radios',
          '#title' => $this->t('Content monitoring'),
          '#options' => [
            'hash' => $this->t('Alert when the content changes (for versioned scripts)'),
            'origin' => $this->t('Monitor the source only (for scripts the vendor updates in place, such as a payment SDK)'),
          ],
          '#default_value' => $record->monitoring,
        ];
        if (str_contains($record->identifier, '?') && !str_ends_with($record->identifier, '?*')) {
          $form['decision']['any_query'] = [
            '#type' => 'checkbox',
            '#title' => $this->t('Authorize this address with any query string'),
            '#description' => $this->t('For a vendor URL that carries a value that changes per view, such as a cache buster or a session parameter. Every variant of %url is then allowed, and its content is monitored by source only.', [
              '%url' => strtok($record->identifier, '?'),
            ]),
          ];
        }
        $form['decision']['pin'] = [
          '#type' => 'checkbox',
          '#title' => $this->t('Pin this exact version with Subresource Integrity'),
          '#description' => $this->t('Browsers then refuse any other version. Only for scripts whose URL names a fixed version and whose server sends CORS headers; many payment providers forbid it for their SDKs.'),
          '#default_value' => $record->sriHash !== NULL,
        ];
        $form['decision']['sri_hash'] = [
          '#type' => 'textfield',
          '#title' => $this->t('Integrity value'),
          '#description' => $this->t('The version the check downloaded is filled in when there is one; or paste the value the vendor publishes.'),
          '#default_value' => $record->sriHash ?? $record->currentHash,
          '#maxlength' => 128,
          '#states' => ['visible' => [':input[name="pin"]' => ['checked' => TRUE]]],
        ];
      }
      // The decision covers the content shown here; if a newer version
      // arrives before it is submitted, it is refused.
      $form['decision']['reviewed_hash'] = [
        '#type' => 'hidden',
        // A default value, so that what comes back is what the reviewer's
        // page held, not what the form is rebuilt with on submission.
        '#default_value' => (string) $record->currentHash,
      ];
      $form['decision']['actions'] = ['#type' => 'actions'];
      $form['decision']['actions']['authorize'] = [
        '#type' => 'submit',
        '#value' => $record->isChanged() ? $this->t('Re-authorize this version') : $this->t('Authorize'),
        '#name' => 'authorize',
        '#button_type' => 'primary',
      ];
      if ($record->status !== ScriptStatus::Rejected) {
        $form['decision']['actions']['reject'] = [
          '#type' => 'submit',
          '#value' => $this->t('Reject'),
          '#name' => 'reject',
        ];
      }
      if ($record->status === ScriptStatus::Authorized) {
        $form['decision']['actions']['revoke'] = [
          '#type' => 'submit',
          '#value' => $this->t('Revoke authorization'),
          '#name' => 'revoke',
        ];
      }
    }

    $history = [];
    foreach ($this->eventLog->load(['script_id' => $record->id], 25) as $event) {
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
      '#attributes' => ['class' => ['cppi-table']],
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
    if (!$this->currentUser()->hasPermission('authorize payment page scripts')) {
      $form_state->setErrorByName('', $this->t('You do not have permission to authorize payment page scripts.'));
      return;
    }
    if (mb_strlen(trim((string) $form_state->getValue('justification'))) < 10) {
      $form_state->setErrorByName('justification', $this->t('Write a justification of at least 10 characters.'));
    }
    $trigger = (string) ($form_state->getTriggeringElement()['#name'] ?? '');
    if ($trigger === 'authorize' && $form_state->getValue('pin')) {
      $hash = trim((string) $form_state->getValue('sri_hash'));
      if (!Integrity::isValid($hash)) {
        $form_state->setErrorByName('sri_hash', $this->t('Enter an integrity value such as sha384-… (SHA-256, SHA-384 or SHA-512, base64).'));
      }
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
    $id = (int) $form_state->get('script_id');
    $justification = trim((string) $form_state->getValue('justification'));
    $account = $this->currentUser();
    switch ((string) ($form_state->getTriggeringElement()['#name'] ?? '')) {
      case 'authorize':
        $reviewed = (string) $form_state->getValue('reviewed_hash');
        $options = ['expected_hash' => $reviewed !== '' ? $reviewed : NULL];
        if ($form_state->hasValue('monitoring')) {
          $options['monitoring'] = (string) $form_state->getValue('monitoring');
          $options['sri_hash'] = $form_state->getValue('pin') ? trim((string) $form_state->getValue('sri_hash')) : NULL;
        }
        try {
          if ($form_state->getValue('any_query')) {
            $pattern = $this->inventory->authorizeAnyQuery($id, $justification, $account);
            $this->messenger()->addStatus($this->t('The address is authorized with any query string.'));
            $form_state->setRedirect('commerce_payment_page_integrity.script', ['script_id' => $pattern]);
            break;
          }
          $this->inventory->authorize($id, $justification, $account, $options);
          $this->messenger()->addStatus($this->t('The script is authorized.'));
        }
        catch (ContentChangedException) {
          $this->messenger()->addError($this->t('The content of this script changed while you were reviewing it, so nothing was authorized. Review the new version below and decide again.'));
          // A fresh page, not a rebuild: a rebuilt form would keep the hash
          // the reviewer saw first, and refuse every later decision.
          $form_state->setRedirect('commerce_payment_page_integrity.script', ['script_id' => $id]);
        }
        break;

      case 'reject':
        $this->inventory->reject($id, $justification, $account);
        $this->messenger()->addStatus($this->t('The script is rejected. Under an enforced policy browsers will not run it.'));
        break;

      case 'revoke':
        $this->inventory->revoke($id, $justification, $account);
        $this->messenger()->addStatus($this->t('The authorization is revoked; the script is awaiting review again.'));
        break;
    }
  }

  /**
   * Builds the rows of the details table.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord $record
   *   The item.
   *
   * @return list<array<int, mixed>>
   *   Table rows.
   */
  protected function detailRows(ScriptRecord $record): array {
    $discovered = match ($record->discoveredVia) {
      'live' => $this->t('a customer page view'),
      'probe' => $this->t('the scheduled check'),
      'ajax' => $this->t('an AJAX response'),
      'manual' => $this->t('added by hand'),
      default => $record->discoveredVia,
    };
    $rows = [
      [$this->t('Type'), $record->type->label()],
      [$this->t('Source'), ['data' => $this->formatter->code($record->identifier), 'class' => ['cppi-break']]],
      [$this->t('Status'), $record->status->label()],
      [
        $this->t('Libraries'),
        $record->libraries ? implode(', ', $record->libraries) : $this->t('None (not declared by a Drupal library)'),
      ],
      [$this->t('First seen'), $this->formatter->time($record->firstSeen)],
      [$this->t('Last seen'), $this->formatter->time($record->lastSeen)],
      [$this->t('Discovered by'), $discovered],
      [
        $this->t('Current content hash'),
        [
          'data' => $record->currentHash !== NULL ? $this->formatter->code($record->currentHash) : ['#markup' => $this->t('Not downloaded yet')],
          'class' => ['cppi-break'],
        ],
      ],
      [
        $this->t('Authorized content hash'),
        [
          'data' => $record->authorizedHash !== NULL
            ? $this->formatter->code($record->authorizedHash)
            : ['#markup' => $record->monitoring === 'origin' ? $this->t('Source monitored, content not pinned') : $this->t('None')],
          'class' => ['cppi-break'],
        ],
      ],
    ];
    if ($record->isChanged()) {
      $rows[] = [$this->t('Content'), $this->t('Changed since authorization')];
    }
    if ($record->sriHash !== NULL) {
      $rows[] = [
        $this->t('Pinned integrity'),
        ['data' => $this->formatter->code($record->sriHash), 'class' => ['cppi-break']],
      ];
    }
    $rows[] = [
      $this->t('Justification'),
      [
        'data' => [
          '#plain_text' => $record->justification !== '' ? $record->justification : (string) $this->t('None yet'),
        ],
      ],
    ];
    $rows[] = [
      $this->t('Decided by'),
      $record->authorizedBy > 0 ? ['data' => $this->formatter->user($record->authorizedBy)] : $this->t('Nobody yet'),
    ];
    $rows[] = [$this->t('Decided on'), $this->formatter->time($record->authorizedAt)];
    return $rows;
  }

}
