<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\FunctionalJavascript;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\Core\Url;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\commerce_payment_page_integrity\Traits\CheckoutSetupTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A block BigPipe would stream onto a payment page is decided like any other.
 *
 * BigPipe turns uncacheable blocks into placeholders and streams them as AJAX
 * commands, whose scripts the browser trusts under 'strict-dynamic'. Every
 * checkout has a session, so BigPipe is on for every customer.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class BigPipeTest extends WebDriverTestBase {

  use CheckoutSetupTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'big_pipe',
    'commerce_product',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
    'commerce_payment_page_integrity',
    'commerce_payment_page_integrity_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Waits until a condition on the site's state holds.
   *
   * @param callable(): bool $condition
   *   The condition.
   * @param string $message
   *   The failure message.
   */
  protected function waitForServer(callable $condition, string $message): void {
    $deadline = microtime(TRUE) + 30;
    while (!$condition()) {
      if (microtime(TRUE) > $deadline) {
        $this->fail($message);
      }
      usleep(100000);
    }
  }

  /**
   * Whether the inventory holds a script whose identifier contains a string.
   *
   * @param string $fragment
   *   Part of the identifier.
   */
  protected function inventoried(string $fragment): bool {
    foreach ($this->container->get(ScriptInventory::class)->list([], NULL) as $record) {
      if (str_contains($record->identifier, $fragment)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * An unauthorized script in a BigPipe placeholder is inventoried and blocked.
   */
  public function testPlaceholderScripts(): void {
    $this->setUpShop();
    $this->drupalPlaceBlock('commerce_payment_page_integrity_test_sneaky', ['region' => 'content']);
    $this->config('commerce_payment_page_integrity.settings')->set('inventory.observe_interval', 0)->save();
    $this->container->get('state')->set('commerce_payment_page_integrity_test.libraries', ['authorized']);
    $customer = $this->drupalCreateUser(['access checkout']);
    $this->drupalLogin($customer);
    $order = $this->createCart($customer);
    $review = Url::fromRoute('commerce_checkout.form', ['commerce_order' => $order->id(), 'step' => 'review']);

    // A customer view inventories the widget's script, wherever it came from.
    $this->drupalGet($review);
    $this->assertJsCondition('window.cppiSneakyRan === true', 10000, 'Without a policy the widget runs.');
    $this->waitForServer(fn (): bool => $this->inventoried('js/sneaky.js'), 'The script of the uncacheable block is inventoried.');

    // Authorize everything else; the widget stays unauthorized.
    $inventory = $this->container->get(ScriptInventory::class);
    foreach ($inventory->list([], NULL) as $record) {
      if (!str_ends_with($record->identifier, 'js/sneaky.js')) {
        $inventory->authorize($record->id, 'Part of the made-up checkout.', $customer);
      }
    }
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $this->drupalGet($review);
    $this->assertJsCondition('window.cppiAuthorizedRan === true && document.readyState === "complete"', 10000);
    $this->assertSession()->pageTextContains('Chat with us');
    $this->assertTrue($this->getSession()->evaluateScript('typeof window.cppiSneakyRan === "undefined"'), 'The unauthorized widget script did not run.');
    $this->waitForServer(fn (): bool => (int) Query::run(\Drupal::database()->select('cppi_violation', 'v')
      ->condition('blocked', '%' . \Drupal::database()->escapeLike('js/sneaky.js') . '%', 'LIKE')
      ->countQuery())->fetchField() > 0, 'The browser reported the blocked widget script.');
  }

}
