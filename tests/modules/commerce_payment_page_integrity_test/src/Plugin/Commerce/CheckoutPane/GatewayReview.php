<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity_test\Plugin\Commerce\CheckoutPane;

use Drupal\commerce_checkout\Attribute\CommerceCheckoutPane;
use Drupal\commerce_checkout\Plugin\Commerce\CheckoutPane\CheckoutPaneBase;
use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A stand-in for a gateway's card form on the review step.
 *
 * Like the review panes of current Stripe and PayPal integrations, it only
 * renders, and only loads the provider's SDK, when the order has a gateway
 * of the right kind selected.
 */
#[CommerceCheckoutPane(
  id: 'commerce_payment_page_integrity_test_gateway_review',
  label: new TranslatableMarkup('Made-up gateway card form'),
  default_step: '_disabled',
)]
class GatewayReview extends CheckoutPaneBase {

  /**
   * {@inheritdoc}
   */
  public function isVisible() {
    if ($this->order->get('payment_gateway')->isEmpty()) {
      return FALSE;
    }
    $gateway = $this->order->get('payment_gateway')->entity;
    return $gateway instanceof PaymentGatewayInterface && $gateway->getPluginId() === 'example_onsite';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $pane_form
   *   The pane form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param array<string, mixed> $complete_form
   *   The complete form.
   *
   * @return array<string, mixed>
   *   The pane form.
   */
  public function buildPaneForm(array $pane_form, FormStateInterface $form_state, array &$complete_form) {
    $pane_form['card'] = ['#markup' => '<div id="made-up-card-element"></div>'];
    $pane_form['#attached']['library'][] = 'commerce_payment_page_integrity_test/gateway_sdk';
    return $pane_form;
  }

}
