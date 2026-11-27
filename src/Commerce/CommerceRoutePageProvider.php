<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Commerce;

use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsStoredPaymentMethodsInterface;
use Drupal\commerce_payment_page_integrity\Page\RoutePageProvider;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The marked routes, knowing when Commerce's payment method form is idle.
 *
 * Without a gateway that saves payment methods, the form for adding one has
 * nothing to offer and refuses everyone, so checking it would only report
 * that refusal at every check. The page keeps its policy, and is checked
 * again once such a gateway is enabled.
 */
class CommerceRoutePageProvider extends RoutePageProvider {

  /**
   * Commerce's form for saving a payment method, in the default settings.
   */
  public const string PAYMENT_METHOD_ADD_ROUTE = 'entity.commerce_payment_method.add_form';

  /**
   * Constructs a CommerceRoutePageProvider.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Routing\RouteProviderInterface $routeProvider
   *   The route provider.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    ConfigFactoryInterface $configFactory,
    RouteProviderInterface $routeProvider,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($configFactory, $routeProvider);
  }

  /**
   * {@inheritdoc}
   */
  public function cacheTags(): array {
    return [...parent::cacheTags(), 'config:commerce_payment_gateway_list'];
  }

  /**
   * {@inheritdoc}
   */
  protected function page(string $route_name): ?SensitivePage {
    $page = parent::page($route_name);
    if ($page !== NULL && $page->probeable && $route_name === self::PAYMENT_METHOD_ADD_ROUTE && !$this->storesPaymentMethods()) {
      return $page->withoutProbe((string) new TranslatableMarkup('No enabled payment gateway saves payment methods, so customers are not offered this form. It is checked once one is enabled.'));
    }
    return $page;
  }

  /**
   * Whether an enabled payment gateway saves payment methods.
   */
  protected function storesPaymentMethods(): bool {
    foreach ($this->entityTypeManager->getStorage('commerce_payment_gateway')->loadByProperties(['status' => TRUE]) as $gateway) {
      try {
        if ($gateway instanceof PaymentGatewayInterface && $gateway->getPlugin() instanceof SupportsStoredPaymentMethodsInterface) {
          return TRUE;
        }
      }
      catch (PluginException) {
        // A gateway whose plugin is gone saves nothing.
      }
    }
    return FALSE;
  }

}
