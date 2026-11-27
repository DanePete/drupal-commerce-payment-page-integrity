<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Page;

use Drupal\commerce_payment\Entity\PaymentGatewayInterface;
use Drupal\commerce_payment\Plugin\Commerce\PaymentGateway\SupportsStoredPaymentMethodsInterface;
use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\UserInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Makes the routes listed in the settings sensitive pages.
 *
 * Covers any page the application providers do not know about: a page that
 * embeds a payment form, a stored payment method form, a cart page with
 * express checkout buttons. Every request to such a route is the same page,
 * whatever its parameters.
 */
class RoutePageProvider implements SensitivePageProviderInterface {

  /**
   * Commerce's form for saving a payment method, in the default settings.
   */
  protected const string PAYMENT_METHOD_ADD_ROUTE = 'entity.commerce_payment_method.add_form';

  /**
   * Constructs a RoutePageProvider.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Routing\RouteProviderInterface $routeProvider
   *   The route provider.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected RouteProviderInterface $routeProvider,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function id(): string {
    return 'route';
  }

  /**
   * {@inheritdoc}
   */
  public function pages(): array {
    $pages = [];
    foreach ($this->routeNames() as $route_name) {
      $page = $this->page($route_name);
      if ($page !== NULL) {
        $pages[$page->id] = $page;
      }
    }
    return $pages;
  }

  /**
   * {@inheritdoc}
   */
  public function fromRouteMatch(RouteMatchInterface $route_match): ?SensitivePage {
    $route_name = (string) $route_match->getRouteName();
    return in_array($route_name, $this->routeNames(), TRUE) ? $this->page($route_name) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function cacheTags(): array {
    return ['config:commerce_payment_page_integrity.settings', 'config:commerce_payment_gateway_list', 'route_match'];
  }

  /**
   * {@inheritdoc}
   */
  public function probeParameters(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareProbe(UserInterface $account, array $pages): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function finishProbe(UserInterface $account, array $parameters): void {}

  /**
   * {@inheritdoc}
   */
  public function cleanupProbe(UserInterface $account, bool $everything): void {}

  /**
   * {@inheritdoc}
   */
  public function requirements(): array {
    return [];
  }

  /**
   * Returns the configured route names.
   *
   * @return list<string>
   *   Route names.
   */
  protected function routeNames(): array {
    return array_values(array_filter((array) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('pages.routes'), 'is_string'));
  }

  /**
   * Builds the page of a route.
   *
   * @param string $route_name
   *   The route name.
   */
  protected function page(string $route_name): ?SensitivePage {
    try {
      $route = $this->routeProvider->getRouteByName($route_name);
    }
    catch (RouteNotFoundException) {
      return NULL;
    }
    $methods = $route->getMethods();
    $get = !$methods || in_array('GET', $methods, TRUE);
    $page = new SensitivePage(
      'route.' . $route_name,
      (string) new TranslatableMarkup('Route @route (@path)', ['@route' => $route_name, '@path' => $route->getPath()]),
      $route_name,
      [],
      array_values($route->compile()->getPathVariables()),
      $get,
      $get ? '' : (string) new TranslatableMarkup('The route does not answer GET requests.'),
      $this->id(),
    );
    // Without a gateway that saves payment methods the form has nothing to
    // offer, and checking it would only report the refusal at every check.
    // The page keeps its policy, and is checked again once such a gateway is
    // enabled.
    if ($get && $route_name === self::PAYMENT_METHOD_ADD_ROUTE && !$this->storesPaymentMethods()) {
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

  /**
   * {@inheritdoc}
   */
  public function probePlan(SensitivePage $page, array $prepared): array {
    return [['variant' => '', 'label' => '', 'skip' => NULL, 'parameters' => []]];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareVariant(SensitivePage $page, string $variant, array $prepared): void {
  }

  /**
   * {@inheritdoc}
   */
  public function verifyProbe(SensitivePage $page, string $variant, string $html, array $prepared): \Stringable|string|null {
    return NULL;
  }

}
