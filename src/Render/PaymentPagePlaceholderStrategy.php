<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Render;

use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\Render\Placeholder\PlaceholderStrategyInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Renders placeholders on payment pages into the page itself.
 *
 * BigPipe streams placeholders after the page as AJAX commands, and the
 * scripts those commands add are inserted by Drupal's JavaScript, which the
 * browser trusts under 'strict-dynamic'. Every checkout has a session, so
 * BigPipe would deliver every uncacheable block on a payment page that way,
 * past the nonce, the inventory and the reports. Claiming the placeholders
 * before BigPipe does makes them render as part of the page, where every
 * script they bring is decided like any other.
 */
class PaymentPagePlaceholderStrategy implements PlaceholderStrategyInterface {

  /**
   * Constructs a PaymentPagePlaceholderStrategy.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $resolver
   *   The payment page resolver.
   */
  public function __construct(
    protected RequestStack $requestStack,
    protected SensitivePageResolver $resolver,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $placeholders
   *   The placeholders.
   *
   * @return array<string, mixed>
   *   The placeholders this strategy renders in place: all of them on a
   *   payment page, none elsewhere.
   */
  public function processPlaceholders(array $placeholders) {
    $request = $this->requestStack->getCurrentRequest();
    if ($request === NULL || $this->requestStack->getParentRequest() !== NULL) {
      return [];
    }
    return $this->resolver->fromRequest($request) !== NULL ? $placeholders : [];
  }

}
