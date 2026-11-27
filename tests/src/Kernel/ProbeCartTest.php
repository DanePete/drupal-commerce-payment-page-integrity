<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_checkout\Entity\CheckoutFlow;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_payment_page_integrity\Commerce\CheckoutPageProvider;
use Drupal\commerce_payment_page_integrity\Commerce\ProbeCart;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The check's carts: one per checkout flow, and only its own are deleted.
 */
#[CoversClass(ProbeCart::class)]
#[CoversClass(CheckoutPageProvider::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ProbeCartTest extends IntegrityKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $variation = ProductVariation::create([
      'type' => 'default',
      'sku' => 'ACME-1',
      'price' => ['number' => '5.00', 'currency_code' => 'USD'],
      'status' => 1,
    ]);
    $variation->save();
    Product::create([
      'type' => 'default',
      'title' => 'Acme anvil',
      'variations' => [$variation],
      'stores' => [$this->store],
      'status' => 1,
    ])->save();
  }

  /**
   * Creates a draft order for an account.
   *
   * @param int $uid
   *   The account.
   * @param int $created
   *   When it was created.
   * @param bool $marked
   *   Whether the check marked it as its own.
   */
  protected function draft(int $uid, int $created, bool $marked): OrderInterface {
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'uid' => $uid,
      'mail' => 'customer@example.test',
      'state' => 'draft',
      'cart' => TRUE,
      'created' => $created,
    ]);
    if ($marked) {
      $order->setData(ProbeCart::DATA_KEY, TRUE);
    }
    $order->save();
    return $order;
  }

  /**
   * A site with two checkout flows is checked through both.
   */
  public function testOneCartPerCheckoutFlow(): void {
    CheckoutFlow::create([
      'id' => 'wholesale',
      'label' => 'Wholesale',
      'plugin' => 'multistep_default',
    ])->save();
    $this->container()->get(SensitivePageResolver::class)->reset();
    $account = $this->container()->get(ProbeAccount::class)->ensure();
    $provider = $this->container()->get(CheckoutPageProvider::class);
    $pages = array_values($this->container()->get(SensitivePageResolver::class)->all());

    $prepared = $provider->prepareProbe($account, $pages);
    $flows = array_keys($prepared['_orders']);
    sort($flows);
    $this->assertSame(['default', 'wholesale'], $flows, 'Each flow has a cart of its own.');
    $storage = $this->container()->get('entity_type.manager')->getStorage('commerce_order');
    foreach (['default', 'wholesale'] as $flow) {
      $order = $storage->load($prepared['_orders'][$flow]);
      $this->assertInstanceOf(OrderInterface::class, $order);
      $this->assertSame($flow, $order->get('checkout_flow')->target_id, 'The ' . $flow . ' cart is on the ' . $flow . ' flow.');
      $this->assertTrue($order->getData(ProbeCart::DATA_KEY), 'It is marked as the check\'s own.');
      $this->assertTrue($order->hasItems(), 'The stored cart holds its item: checkout refuses an empty one.');
    }

    // Each page is requested with the cart of its own flow.
    $review = $this->container()->get(SensitivePageResolver::class)->get('checkout.wholesale.review');
    $this->assertNotNull($review);
    $plan = $provider->probePlan($review, $prepared);
    $this->assertSame((int) $prepared['_orders']['wholesale'], (int) $plan[0]['parameters']['commerce_order']);
    $default_review = $this->container()->get(SensitivePageResolver::class)->get('checkout.default.review');
    $this->assertNotNull($default_review);
    $this->assertSame((int) $prepared['_orders']['default'], (int) $provider->probePlan($default_review, $prepared)[0]['parameters']['commerce_order']);
  }

  /**
   * Only the carts the check made are ever deleted.
   *
   * A merchant may choose an existing account for the check; its own draft
   * orders (staff-made, abandoned carts) are not ours to delete.
   */
  public function testOnlyMarkedCartsAreDeleted(): void {
    $account = $this->createUser([], 'probe.person');
    $now = \Drupal::time()->getCurrentTime();
    $own_old = $this->draft((int) $account->id(), $now - 7200, TRUE);
    $own_new = $this->draft((int) $account->id(), $now - 60, TRUE);
    $real_old = $this->draft((int) $account->id(), $now - 7200, FALSE);
    $cart = $this->container()->get(ProbeCart::class);

    $this->assertSame(1, $cart->deleteStale($account, $now), 'The check\'s own stale cart goes.');
    $load = static fn (OrderInterface $order): ?OrderInterface => Order::load($order->id());
    $this->assertNull($load($own_old));
    $this->assertNotNull($load($own_new), 'A recent cart of the check stays.');
    $this->assertNotNull($load($real_old), 'The account\'s own old cart is not touched.');

    $this->assertSame(1, $cart->deleteStale($account, $now, TRUE), 'Uninstalling removes all of the check\'s carts.');
    $this->assertNull($load($own_new));
    $this->assertNotNull($load($real_old), 'And still none of the account\'s own.');
  }

}
