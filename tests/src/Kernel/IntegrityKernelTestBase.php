<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\commerce_order\Kernel\OrderKernelTestBase;

/**
 * Sets up Commerce checkout with this module installed.
 */
abstract class IntegrityKernelTestBase extends OrderKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = [
    'filter',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
    'commerce_payment_page_integrity',
  ];

  /**
   * The tables this module defines.
   */
  protected const array TABLES = [
    'cppi_script',
    'cppi_script_page',
    'cppi_event',
    'cppi_alert',
    'cppi_violation',
    'cppi_page',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('commerce_payment');
    $this->installEntitySchema('commerce_payment_method');
    $this->installConfig(['commerce_checkout', 'commerce_payment', 'commerce_payment_page_integrity']);
    $this->installSchema('commerce_payment_page_integrity', static::TABLES);
    $this->installSchema('user', ['users_data']);
    // Alert emails and the check build URLs.
    $this->container()->get('router.builder')->rebuild();
  }

  /**
   * Returns the test container; Drupal 12 declares the property nullable.
   */
  protected function container(): ContainerBuilder {
    assert($this->container !== NULL);
    return $this->container;
  }

  /**
   * Returns a made-up page for tests that do not need a real one.
   *
   * @param string $id
   *   The page ID.
   */
  protected function page(string $id = 'checkout.default.review'): SensitivePage {
    return new SensitivePage($id, 'Default checkout: Review', 'commerce_checkout.form', ['step' => 'review'], ['commerce_order'], TRUE, '', 'checkout');
  }

}
