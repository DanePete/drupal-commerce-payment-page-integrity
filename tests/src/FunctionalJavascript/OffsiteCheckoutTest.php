<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\FunctionalJavascript;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

// cspell:ignore Bergsport Kletterseil Musterstraße SEIL
/**
 * An offsite gateway completes a purchase under an enforced policy.
 *
 * The other browser test uses an onsite gateway, core's minimal theme and a
 * US store. This one changes all three: an offsite redirect gateway (the
 * payment step posts the customer to the provider and back, as PayPal,
 * Mollie and many others do), Olivero as the storefront theme, and a store
 * in Germany that sells in euros.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class OffsiteCheckoutTest extends WebDriverTestBase {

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
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'olivero';

  /**
   * The store.
   */
  protected StoreInterface $shop;

  /**
   * The product variation sold.
   */
  protected ProductVariationInterface $variation;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Olivero leaves core in Drupal 12; the purchase is the same in Stark.
    $this->defaultTheme = is_dir(DRUPAL_ROOT . '/core/themes/olivero') ? 'olivero' : 'stark';
    parent::setUp();
    $this->container->get('commerce_price.currency_importer')->import('EUR');
    $store = $this->container->get('entity_type.manager')->getStorage('commerce_store')->create([
      'type' => 'online',
      'uid' => 1,
      'name' => 'Northwind Bergsport',
      'mail' => 'shop@example.test',
      'default_currency' => 'EUR',
      'timezone' => 'Europe/Berlin',
      'address' => [
        'country_code' => 'DE',
        'address_line1' => 'Musterstraße 1',
        'locality' => 'Berlin',
        'postal_code' => '10115',
      ],
      'billing_countries' => ['DE', 'AT', 'CH'],
      'is_default' => TRUE,
    ]);
    $store->save();
    assert($store instanceof StoreInterface);
    $this->shop = $store;
    // The example provider approves payments over 20.
    $variation = ProductVariation::create([
      'type' => 'default',
      'sku' => 'ACME-SEIL-50',
      'price' => ['number' => '49.00', 'currency_code' => 'EUR'],
      'status' => 1,
    ]);
    $variation->save();
    $this->variation = $variation;
    Product::create([
      'type' => 'default',
      'title' => 'Acme Kletterseil',
      'variations' => [$variation],
      'stores' => [$store],
      'status' => 1,
    ])->save();
    PaymentGateway::create([
      'id' => 'offsite',
      'label' => 'Provider',
      'plugin' => 'example_offsite_redirect',
      'configuration' => [
        'redirect_method' => 'post',
        'display_label' => 'Pay with the provider',
        'mode' => 'test',
        'payment_method_types' => ['credit_card'],
        'collect_billing_information' => FALSE,
      ],
    ])->save();
    $this->config('commerce_payment_page_integrity.settings')->set('inventory.observe_interval', 0)->save();
  }

  /**
   * Creates a cart at the first checkout step.
   *
   * @param \Drupal\Core\Session\AccountInterface $customer
   *   The customer.
   */
  protected function createCart(AccountInterface $customer): OrderInterface {
    $item = OrderItem::create([
      'type' => 'default',
      'purchased_entity' => $this->variation,
      'quantity' => 1,
      'unit_price' => $this->variation->getPrice(),
    ]);
    $item->save();
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->shop->id(),
      'uid' => $customer->id(),
      'mail' => $customer->getEmail() ?: 'customer@example.test',
      'cart' => TRUE,
      'state' => 'draft',
      'order_items' => [$item],
      'checkout_flow' => 'default',
    ]);
    $order->save();
    return $order;
  }

  /**
   * Walks one order from order information to the provider and back.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   */
  protected function purchase(OrderInterface $order): void {
    $this->drupalGet(Url::fromRoute('commerce_checkout.form', [
      'commerce_order' => $order->id(),
      'step' => 'order_information',
    ]));
    $this->getSession()->getPage()->pressButton('Continue to review');
    $this->assertNotNull($this->assertSession()->waitForButton('Pay and complete purchase'));
    $this->getSession()->getPage()->pressButton('Pay and complete purchase');
    // The payment step posts to the provider, which sends the customer back.
    $this->assertTrue($this->getSession()->wait(30000, 'window.location.pathname.endsWith("/complete")'), 'The customer came back from the provider to the completion page.');
    $this->assertSession()->pageTextContains('Your order number is ' . $order->id());
  }

  /**
   * Inventory a purchase, authorize what it used, then buy under enforce.
   */
  public function testOffsitePurchase(): void {
    $customer = $this->drupalCreateUser(['access checkout']);
    $this->drupalLogin($customer);
    $this->purchase($this->createCart($customer));

    // Every payment page of the journey was inventoried, the step that sends
    // the customer to the provider included.
    $inventory = $this->container->get(ScriptInventory::class);
    $deadline = microtime(TRUE) + 15;
    while (!$this->hasScript($inventory, 'offsite-redirect.js')) {
      if (microtime(TRUE) > $deadline) {
        $this->fail('The payment step was inventoried.');
      }
      usleep(100000);
    }
    if ($this->defaultTheme === 'olivero') {
      $this->assertTrue($this->hasScript($inventory, 'core/themes/olivero/'), 'The storefront theme\'s own scripts are inventoried.');
    }
    foreach ($inventory->list([], NULL) as $record) {
      $inventory->authorize($record->id, 'Part of the made-up checkout.', $customer);
    }

    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $order = $this->createCart($customer);
    $this->drupalGet(Url::fromRoute('commerce_checkout.form', [
      'commerce_order' => $order->id(),
      'step' => 'order_information',
    ]));
    // Olivero's navigation helpers ran, and its scripts carry the nonce.
    if ($this->defaultTheme === 'olivero') {
      $this->assertJsCondition('typeof Drupal.olivero === "object" && [...document.scripts].some((script) => script.src.includes("/olivero/") && script.nonce !== "")', 10000, 'Olivero\'s scripts run with the policy\'s nonce.');
    }
    $this->purchase($order);
    $order = $this->container->get('entity_type.manager')->getStorage('commerce_order')->loadUnchanged((int) $order->id());
    assert($order instanceof OrderInterface);
    $this->assertSame('completed', $order->getState()->getId());
    $this->assertTrue($order->isPaid(), 'The provider\'s payment was recorded.');
    $this->assertSame('EUR', $order->getTotalPaid()?->getCurrencyCode());
    $this->assertSame(0, (int) Query::run(\Drupal::database()->select('cppi_violation', 'v')->countQuery())->fetchField(), 'Nothing the purchase needed was blocked.');
  }

  /**
   * Whether the inventory has a script whose identifier contains a string.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param string $fragment
   *   Part of the identifier.
   */
  protected function hasScript(ScriptInventory $inventory, string $fragment): bool {
    foreach ($inventory->list([], NULL) as $record) {
      if (str_contains($record->identifier, $fragment)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
