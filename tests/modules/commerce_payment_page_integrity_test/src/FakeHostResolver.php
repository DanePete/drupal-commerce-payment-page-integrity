<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity_test;

use Drupal\commerce_payment_page_integrity\Monitor\HostResolver;
use Drupal\Core\State\StateInterface;

/**
 * Resolves hosts from state, falling back to real resolution.
 */
class FakeHostResolver extends HostResolver {

  /**
   * Constructs a FakeHostResolver.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function resolve(string $host): array {
    $map = (array) $this->state->get('commerce_payment_page_integrity_test.hosts', []);
    if (isset($map[$host])) {
      return array_values((array) $map[$host]);
    }
    // Every example.test host is "public" unless a test says otherwise.
    if (str_ends_with($host, '.example.test')) {
      return ['93.184.215.14'];
    }
    return parent::resolve($host);
  }

}
