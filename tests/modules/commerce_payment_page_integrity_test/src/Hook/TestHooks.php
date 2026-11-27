<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity_test\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Puts known scripts on checkout pages, as state tells it to.
 */
class TestHooks {

  /**
   * Constructs TestHooks.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_form_alter().
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $form_id
   *   The form ID.
   */
  #[Hook('form_alter')]
  public function formAlter(array &$form, FormStateInterface $form_state, string $form_id): void {
    if (!str_starts_with($form_id, 'commerce_checkout_flow_')) {
      return;
    }
    foreach ((array) $this->state->get('commerce_payment_page_integrity_test.libraries', []) as $library) {
      $form['#attached']['library'][] = 'commerce_payment_page_integrity_test/' . $library;
    }
    $inline = (string) $this->state->get('commerce_payment_page_integrity_test.inline', '');
    if ($inline !== '') {
      $form['#attached']['html_head'][] = [
        ['#tag' => 'script', '#value' => $inline],
        'commerce_payment_page_integrity_test_inline',
      ];
    }
    $form['#cache']['max-age'] = 0;
  }

}
