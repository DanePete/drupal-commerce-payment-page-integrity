<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Form;

use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Adds and authorizes an external script source by hand.
 *
 * Payment SDKs load further scripts at run time, from origins that never
 * appear in the page markup. With 'strict-dynamic' those are trusted through
 * the SDK, but the companion report-only policy (and the allowlist policy, if
 * 'strict-dynamic' is off) only accepts origins in the inventory, so the
 * merchant records them here, with a justification like any other script.
 */
class ScriptAddForm extends FormBase {

  use AutowireTrait;

  /**
   * Constructs a ScriptAddForm.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   */
  public function __construct(
    protected ScriptInventory $inventory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_script_add';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['url'] = [
      '#type' => 'url',
      '#title' => $this->t('Script URL or origin'),
      '#description' => $this->t('For example https://js.example.test/ for everything a provider serves from that host. Only https sources can be authorized.'),
      '#required' => TRUE,
      '#maxlength' => 2048,
    ];
    $form['justification'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Justification'),
      '#description' => $this->t('Why payment pages need scripts from this source, and who provides them.'),
      '#required' => TRUE,
      '#rows' => 4,
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Add and authorize'),
      '#button_type' => 'primary',
    ];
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
    $url = trim((string) $form_state->getValue('url'));
    $parts = parse_url($url);
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['fragment'])) {
      $form_state->setErrorByName('url', $this->t('Enter an absolute https URL without credentials or fragment.'));
    }
    elseif (str_contains((string) $parts['host'], '*')) {
      $form_state->setErrorByName('url', $this->t('Enter one host; a wildcard would authorize every script on hosts nobody reviewed.'));
    }
    elseif (self::isSharedHost(strtolower((string) $parts['host'])) && in_array($parts['path'] ?? '/', ['', '/'], TRUE)) {
      $form_state->setErrorByName('url', $this->t("Anyone can publish scripts on @host, so authorizing all of it would authorize theirs too. Enter the script's full URL, or a path for its version (for example https://@host/npm/package@1.2.3/).", [
        '@host' => $parts['host'],
      ]));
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
    $url = trim((string) $form_state->getValue('url'));
    $parts = parse_url($url) ?: [];
    // Normalized the same way as sources found in pages.
    $normalized = 'https://' . strtolower((string) ($parts['host'] ?? '')) . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
    $id = $this->inventory->addExternal($normalized, trim((string) $form_state->getValue('justification')), $this->currentUser());
    $this->messenger()->addStatus($this->t('The source is in the inventory and authorized.'));
    $form_state->setRedirect('commerce_payment_page_integrity.script', ['script_id' => $id]);
  }

  /**
   * Whether a host serves scripts that anyone can publish.
   *
   * @param string $host
   *   The lowercased host.
   */
  public static function isSharedHost(string $host): bool {
    $exact = [
      'cdn.jsdelivr.net',
      'cdnjs.cloudflare.com',
      'unpkg.com',
      'ajax.googleapis.com',
      'code.jquery.com',
      'cdn.skypack.dev',
      'esm.sh',
      'ga.jspm.io',
      'raw.githubusercontent.com',
      'gist.githubusercontent.com',
      'storage.googleapis.com',
    ];
    $suffixes = [
      '.s3.amazonaws.com',
      '.cloudfront.net',
      '.azureedge.net',
      '.blob.core.windows.net',
      '.firebaseapp.com',
      '.web.app',
      '.github.io',
      '.netlify.app',
      '.vercel.app',
      '.pages.dev',
      '.workers.dev',
    ];
    if (in_array($host, $exact, TRUE)) {
      return TRUE;
    }
    foreach ($suffixes as $suffix) {
      if (str_ends_with($host, $suffix)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
