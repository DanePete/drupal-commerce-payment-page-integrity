<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Commerce;

use Drupal\commerce_checkout\Entity\CheckoutFlowInterface;
use Drupal\commerce_checkout\Resolver\ChainCheckoutFlowResolverInterface;
use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_order\OrderItemStorageInterface;
use Drupal\commerce_order\Resolver\ChainOrderTypeResolverInterface;
use Drupal\commerce_product\Entity\ProductInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_store\Entity\StoreInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\user\UserInterface;

/**
 * Creates and removes the cart the scheduled check checks out with.
 *
 * Checkout steps only render for a customer whose cart has an item, so each
 * check creates a draft cart order for the probe account, requests the
 * payment pages, and deletes the order. The order is built with the entity
 * API rather than the cart manager, so add-to-cart events (and anything that
 * listens to them, such as analytics or stock reservation) do not fire; the
 * order refresh still runs, exactly as for a customer. No payment is ever
 * attempted: the step that processes payment is never requested.
 */
class ProbeCart {

  /**
   * State key holding the chosen probe product variation ID.
   */
  public const string STATE_VARIATION = 'commerce_payment_page_integrity.probe_variation';

  /**
   * The order data key marking an order the check created.
   */
  public const string DATA_KEY = 'commerce_payment_page_integrity_probe';

  /**
   * Draft probe orders older than this are left over from a failed check.
   */
  private const int STALE_AFTER = 3600;

  /**
   * Constructs a ProbeCart.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\commerce_order\Resolver\ChainOrderTypeResolverInterface $orderTypeResolver
   *   The order type resolver.
   * @param \Drupal\commerce_checkout\Resolver\ChainCheckoutFlowResolverInterface $checkoutFlowResolver
   *   The checkout flow resolver.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected StateInterface $state,
    protected ChainOrderTypeResolverInterface $orderTypeResolver,
    protected ChainCheckoutFlowResolverInterface $checkoutFlowResolver,
  ) {}

  /**
   * Returns the variation the probe cart holds.
   *
   * The configured one when it is still purchasable; otherwise the first
   * active variation of a published product in a published store.
   */
  public function variation(): ?ProductVariationInterface {
    return $this->candidates()[0] ?? NULL;
  }

  /**
   * Returns the variations the probe cart may hold, preferred first.
   *
   * @return list<\Drupal\commerce_product\Entity\ProductVariationInterface>
   *   Usable variations: the configured one, then the first few active ones.
   */
  protected function candidates(): array {
    $storage = $this->entityTypeManager->getStorage('commerce_product_variation');
    $candidates = [];
    $configured = (int) $this->state->get(self::STATE_VARIATION, 0);
    if ($configured > 0) {
      $variation = $storage->load($configured);
      if ($variation instanceof ProductVariationInterface && $this->usable($variation)) {
        $candidates[(int) $variation->id()] = $variation;
      }
    }
    $ids = $storage->getQuery()->accessCheck(FALSE)->condition('status', 1)->sort('variation_id')->range(0, 25)->execute();
    foreach ($storage->loadMultiple($ids) as $variation) {
      if ($variation instanceof ProductVariationInterface && !isset($candidates[(int) $variation->id()]) && $this->usable($variation)) {
        $candidates[(int) $variation->id()] = $variation;
      }
    }
    return array_values($candidates);
  }

  /**
   * Creates a probe cart, positioned so every probed step is reachable.
   *
   * @param \Drupal\user\UserInterface $customer
   *   The probe account.
   * @param callable(\Drupal\commerce_checkout\Entity\CheckoutFlowInterface): list<string> $steps
   *   Returns, for the order's checkout flow, the step IDs the check will
   *   request, in flow order.
   * @param string|null $flow_id
   *   The checkout flow the cart must check out with, or NULL for whichever
   *   the site resolves. A product whose order type uses that flow is
   *   preferred; failing one, the flow is set on the cart directly.
   *
   * @throws \RuntimeException
   *   When no usable product variation exists.
   */
  public function create(UserInterface $customer, callable $steps, ?string $flow_id = NULL): OrderInterface {
    $candidates = $this->candidates();
    if (!$candidates) {
      throw new \RuntimeException('No purchasable product variation is available for the check\'s cart. Choose one in the settings.');
    }
    $order = NULL;
    $flow = NULL;
    foreach ($candidates as $variation) {
      [$order, $flow] = $this->build($customer, $variation);
      if ($flow_id === NULL || $flow->id() === $flow_id) {
        break;
      }
    }
    assert($order instanceof OrderInterface && $flow instanceof CheckoutFlowInterface);
    if ($flow_id !== NULL && $flow->id() !== $flow_id) {
      // No product resolves to this flow, as on a site whose second flow is
      // chosen by a custom resolver: check out with the first product anyway.
      [$order] = $this->build($customer, $candidates[0]);
      $forced = $this->entityTypeManager->getStorage('commerce_checkout_flow')->load($flow_id);
      if (!$forced instanceof CheckoutFlowInterface) {
        throw new \RuntimeException(sprintf('The checkout flow %s does not exist.', $flow_id));
      }
      $flow = $forced;
    }
    $order->set('checkout_flow', $flow);
    // Customers may revisit earlier steps but not skip ahead, so the order is
    // placed on the last step the check requests.
    $step_ids = $steps($flow);
    if ($step_ids) {
      $order->set('checkout_step', end($step_ids));
    }
    // Marked, so that cleanup never touches an order this module did not
    // create, whatever account the merchant chose for the check.
    $order->setData(self::DATA_KEY, TRUE);
    // The items are saved first and set again, so that the stored order
    // holds them: checkout refuses an order with none.
    $items = $order->getItems();
    foreach ($items as $item) {
      $item->save();
    }
    $order->set('order_items', $items);
    $order->save();
    return $order;
  }

  /**
   * Builds an unsaved probe order for a variation and resolves its flow.
   *
   * @param \Drupal\user\UserInterface $customer
   *   The probe account.
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   *
   * @return array{0: \Drupal\commerce_order\Entity\OrderInterface, 1: \Drupal\commerce_checkout\Entity\CheckoutFlowInterface}
   *   The order and its flow.
   */
  protected function build(UserInterface $customer, ProductVariationInterface $variation): array {
    $store = $this->store($variation);
    if ($store === NULL) {
      throw new \RuntimeException('The check\'s product is not in a published store.');
    }
    $order_item_storage = $this->entityTypeManager->getStorage('commerce_order_item');
    assert($order_item_storage instanceof OrderItemStorageInterface);
    $order_item = $order_item_storage->createFromPurchasableEntity($variation, ['quantity' => 1]);
    assert($order_item instanceof OrderItemInterface);
    $order = $this->entityTypeManager->getStorage('commerce_order')->create([
      'type' => $this->orderTypeResolver->resolve($order_item),
      'store_id' => $store->id(),
      'uid' => $customer->id(),
      'mail' => $customer->getEmail() ?: 'payment-page-probe@example.invalid',
      'cart' => TRUE,
      'state' => 'draft',
      'order_items' => [$order_item],
    ]);
    assert($order instanceof OrderInterface);
    return [$order, $this->checkoutFlowResolver->resolve($order)];
  }

  /**
   * Deletes a probe order.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   */
  public function delete(OrderInterface $order): void {
    $order->delete();
  }

  /**
   * Deletes draft orders the check created and left behind.
   *
   * @param \Drupal\user\UserInterface $customer
   *   The probe account.
   * @param int $now
   *   The current time.
   * @param bool $all
   *   Delete every draft order of the account, regardless of age.
   *
   * @return int
   *   The number deleted.
   */
  public function deleteStale(UserInterface $customer, int $now, bool $all = FALSE): int {
    $storage = $this->entityTypeManager->getStorage('commerce_order');
    $query = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('uid', $customer->id())
      ->condition('state', 'draft')
      ->sort('order_id')
      ->range(0, 200);
    if (!$all) {
      $query->condition('created', $now - self::STALE_AFTER, '<');
    }
    $orders = array_filter($storage->loadMultiple($query->execute()), static fn ($order): bool => $order instanceof OrderInterface && $order->getData(self::DATA_KEY) === TRUE);
    $storage->delete($orders);
    return count($orders);
  }

  /**
   * Whether a variation can go into the probe cart.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   */
  protected function usable(ProductVariationInterface $variation): bool {
    $product = $variation->getProduct();
    return $variation->isPublished() && $variation->getPrice() !== NULL && $product instanceof ProductInterface && $product->isPublished() && $this->store($variation) !== NULL;
  }

  /**
   * Returns the first published store the variation's product is sold in.
   *
   * @param \Drupal\commerce_product\Entity\ProductVariationInterface $variation
   *   The variation.
   */
  protected function store(ProductVariationInterface $variation): ?StoreInterface {
    foreach ($variation->getStores() as $store) {
      if ($store instanceof StoreInterface && $store->isPublished()) {
        return $store;
      }
    }
    return NULL;
  }

}
