<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Traits;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItem;
use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_product\Entity\Product;
use Drupal\commerce_product\Entity\ProductVariation;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Builds a small made-up store to check out from.
 */
trait CheckoutSetupTrait {

  /**
   * The store.
   */
  protected StoreInterface $shop;

  /**
   * The product variation in every cart.
   */
  protected ProductVariationInterface $variation;

  /**
   * Creates a store, a product and payment gateways.
   */
  protected function setUpShop(): void {
    $this->container->get('commerce_price.currency_importer')->import('USD');
    $store = $this->container->get('entity_type.manager')->getStorage('commerce_store')->create([
      'type' => 'online',
      'uid' => 1,
      'name' => 'Northwind Outfitters',
      'mail' => 'shop@example.test',
      'default_currency' => 'USD',
      'timezone' => 'America/Chicago',
      'address' => [
        'country_code' => 'US',
        'address_line1' => '1 Acme Way',
        'locality' => 'Springfield',
        'administrative_area' => 'IL',
        'postal_code' => '62701',
      ],
      'billing_countries' => ['US'],
      'is_default' => TRUE,
    ]);
    $store->save();
    assert($store instanceof StoreInterface);
    $this->shop = $store;

    $variation = ProductVariation::create([
      'type' => 'default',
      'sku' => 'ACME-ROPE-10',
      'price' => ['number' => '19.99', 'currency_code' => 'USD'],
      'status' => 1,
    ]);
    $variation->save();
    $this->variation = $variation;
    Product::create([
      'type' => 'default',
      'title' => 'Acme climbing rope',
      'variations' => [$variation],
      'stores' => [$store],
      'status' => 1,
    ])->save();

    PaymentGateway::create([
      'id' => 'manual',
      'label' => 'Manual',
      'plugin' => 'manual',
      'configuration' => [
        'display_label' => 'Cash on delivery',
        'instructions' => ['value' => 'Pay the courier.', 'format' => 'plain_text'],
      ],
      'weight' => 10,
    ])->save();
  }

  /**
   * Creates a cart for a customer, positioned at a checkout step.
   *
   * @param \Drupal\Core\Session\AccountInterface $customer
   *   The customer.
   * @param string $step
   *   The furthest step the customer may visit.
   */
  protected function createCart(AccountInterface $customer, string $step = 'review'): OrderInterface {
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
      'checkout_step' => $step,
    ]);
    $order->save();
    return $order;
  }

}
