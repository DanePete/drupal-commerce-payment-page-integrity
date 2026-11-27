<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\FunctionalJavascript;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\commerce_payment_page_integrity\Traits\CheckoutSetupTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A customer pays for an order under an enforced policy, at a person's pace.
 *
 * The card details are typed and the button pressed at once, on each step,
 * with nothing waited for in between: whatever a payment page's scripts do
 * while a person types, the last value typed must reach the server, and the
 * enforced policy must not stop a purchase made of authorized scripts.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class CheckoutAtPersonPaceTest extends WebDriverTestBase {

  use CheckoutSetupTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'commerce_product',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
    'commerce_payment_example',
    'commerce_payment_page_integrity',
    'commerce_payment_page_integrity_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Types the card, presses Continue, then Pay, each at once.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param string $number
   *   The card number.
   */
  protected function purchase(OrderInterface $order, string $number): void {
    $this->drupalGet(Url::fromRoute('commerce_checkout.form', [
      'commerce_order' => $order->id(),
      'step' => 'order_information',
    ]));
    $page = $this->getSession()->getPage();
    $prefix = 'payment_information[add_payment_method][payment_details]';
    // The card form belongs to the card option; when the page shows the
    // choice, make it and wait for the form, as a customer waits to see it.
    $this->assertJsCondition('document.readyState === "complete"');
    $values = (array) $this->getSession()->evaluateScript('[...document.querySelectorAll("input[name=\\"payment_information[payment_method]\\"]")].map((e) => e.value + (e.checked ? "*" : ""))');
    foreach ($values as $value) {
      if (str_contains((string) $value, 'onsite') && !str_ends_with((string) $value, '*')) {
        $page->selectFieldOption('payment_information[payment_method]', (string) $value);
      }
    }
    $card = $this->assertSession()->waitForElementVisible('css', '[name="' . $prefix . '[number]"]', 15000);
    $this->assertNotNull($card, 'The card form is shown. Options: ' . implode(', ', array_map('strval', $values)));
    $page->fillField($prefix . '[number]', $number);
    $page->selectFieldOption($prefix . '[expiration][month]', '12');
    $page->selectFieldOption($prefix . '[expiration][year]', (string) ((int) date('Y') + 2));
    $page->fillField($prefix . '[security_code]', '123');
    $page->pressButton('Continue to review');
    $this->assertNotNull($this->assertSession()->waitForButton('Pay and complete purchase'), 'The review step opened.');
    $page->pressButton('Pay and complete purchase');
    $this->assertTrue($this->getSession()->wait(30000, 'window.location.pathname.endsWith("/complete")'), 'The purchase completed.');
    $this->assertTrue($this->assertSession()->waitForText('Your order number is ' . $order->id()), 'The customer sees the order number.');
  }

  /**
   * Creates a cart for a customer.
   *
   * @param \Drupal\Core\Session\AccountInterface $customer
   *   The customer.
   */
  protected function newCart(AccountInterface $customer): OrderInterface {
    return $this->createCart($customer, 'order_information');
  }

  /**
   * Inventory a purchase, authorize what it used, then buy again under enforce.
   */
  public function testCardPurchase(): void {
    $this->setUpShop();
    PaymentGateway::load('manual')?->delete();
    PaymentGateway::create([
      'id' => 'onsite',
      'label' => 'Card',
      'plugin' => 'example_onsite',
      'configuration' => [
        'api_key' => 'made-up-key',
        'payment_method_types' => ['credit_card'],
        'collect_billing_information' => FALSE,
      ],
      'weight' => 0,
    ])->save();
    $this->config('commerce_payment_page_integrity.settings')->set('inventory.observe_interval', 0)->save();
    $customer = $this->drupalCreateUser(['access checkout', 'manage own commerce_payment_method']);
    $this->drupalLogin($customer);

    // The first purchase inventories every script of the journey.
    $this->purchase($this->newCart($customer), '4111111111111111');
    $inventory = $this->container->get(ScriptInventory::class);
    $deadline = microtime(TRUE) + 20;
    while (count($inventory->list([], NULL)) < 3 && microtime(TRUE) < $deadline) {
      usleep(100000);
    }
    $this->assertNotEmpty($inventory->list([], NULL), 'The payment pages were inventoried.');
    foreach ($inventory->list([], NULL) as $record) {
      $inventory->authorize($record->id, 'Part of the made-up checkout.', $customer);
    }

    // The second purchase runs under the enforced policy, by a customer with
    // no card saved from the first (the page then offers the new card first).
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $customer = $this->drupalCreateUser(['access checkout', 'manage own commerce_payment_method']);
    $this->drupalLogin($customer);
    $order = $this->newCart($customer);
    $this->purchase($order, '4012888888881881');
    $order = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged((int) $order->id());
    assert($order instanceof OrderInterface);
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertTrue($order->isPaid(), 'The payment typed at speed was recorded.');
    $this->assertSame(0, (int) Query::run(\Drupal::database()->select('cppi_violation', 'v')->condition('disposition', 'enforce')->countQuery())->fetchField(), 'Nothing the purchase needed was blocked.');
  }

}
