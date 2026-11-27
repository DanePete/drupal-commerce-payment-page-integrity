<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Tests\BrowserTestBase;
use Drush\TestTraits\DrushTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Drush commands.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class DrushCommandsTest extends BrowserTestBase {

  use DrushTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'commerce_product',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
    'commerce_payment_page_integrity',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Status, export, and the check's exit codes for a deploy pipeline.
   */
  public function testCommands(): void {
    $page = new SensitivePage('checkout.default.review', 'Default checkout: Review', 'commerce_checkout.form', ['step' => 'review'], ['commerce_order']);
    $this->container->get(ScriptInventory::class)->recordObservation($page, [new ObservedScript(ScriptType::File, 'core/misc/drupal.js', 'sha384-' . str_repeat('A', 64))], 'live');

    $this->drush('payment-page-integrity:status', [], ['format' => 'json']);
    $status = json_decode($this->getOutput(), TRUE);
    $this->assertSame('inventory', $status['mode']);
    $this->assertSame(1, $status['scripts']['pending']);
    $this->assertNull($status['last_check']);

    $this->drush('ppi-status');
    $this->assertStringContainsString('Scripts: pending', $this->getOutput());

    $this->drush('payment-page-integrity:export', ['inventory'], ['format' => 'csv']);
    $lines = explode("\n", trim($this->getOutput()));
    $this->assertCount(2, $lines);
    $this->assertStringStartsWith('id,type,identifier,status', $lines[0]);
    $this->assertStringContainsString('core/misc/drupal.js', $lines[1]);

    $this->drush('payment-page-integrity:export');
    $data = json_decode($this->getOutput(), TRUE);
    $this->assertSame(['context', 'inventory', 'history', 'alerts', 'violations', 'pages'], array_keys($data));

    $this->drush('payment-page-integrity:export', ['all'], ['format' => 'csv'], NULL, NULL, 2);
    $this->assertStringContainsString('Choose a dataset', $this->getErrorOutput());

    // The site has no product, so the check cannot prepare its cart: a
    // failure, which every --fail-on value except "never" reports.
    $this->drush('payment-page-integrity:check', [], ['uri' => $this->baseUrl, 'fail-on' => 'failure'], NULL, NULL, 1);
    $this->assertStringContainsString('FAILED', $this->getOutput());
    $this->drush('payment-page-integrity:check', [], ['uri' => $this->baseUrl, 'fail-on' => 'never']);
    $this->drush('payment-page-integrity:check', [], ['fail-on' => 'sometimes'], NULL, NULL, 2);
  }

}
