<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Page;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Routing\RouteMatchInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Decides which pages are sensitive, by asking the page providers.
 *
 * Providers are services tagged
 * "commerce_payment_page_integrity.sensitive_page_provider". The first one
 * that recognizes a route wins; a page ID listed as excluded in the settings
 * is never sensitive. The resolver also decides whether the scheduled check
 * can request a page: only when every route parameter the page needs is one
 * the engine or a provider can supply.
 */
class SensitivePageResolver {

  /**
   * Request attribute caching the page of a request.
   */
  private const string REQUEST_ATTRIBUTE = '_commerce_payment_page_integrity_page';

  /**
   * Parameters the engine supplies itself: the probe account.
   */
  public const array ENGINE_PARAMETERS = ['user'];

  /**
   * The providers, in registration order.
   *
   * @var list<\Drupal\commerce_payment_page_integrity\Page\SensitivePageProviderInterface>
   */
  protected array $providers = [];

  /**
   * Every page, once collected for this request.
   *
   * @var array<string, \Drupal\commerce_payment_page_integrity\Page\SensitivePage>|null
   */
  protected ?array $all = NULL;

  /**
   * Constructs a SensitivePageResolver.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Adds a provider; called by the service collector.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageProviderInterface $provider
   *   The provider.
   */
  public function addProvider(SensitivePageProviderInterface $provider): void {
    $this->providers[] = $provider;
    $this->all = NULL;
  }

  /**
   * Returns the providers.
   *
   * @return list<\Drupal\commerce_payment_page_integrity\Page\SensitivePageProviderInterface>
   *   The providers.
   */
  public function providers(): array {
    return $this->providers;
  }

  /**
   * Returns a provider by ID.
   *
   * @param string $id
   *   The provider ID, as in SensitivePage::$provider.
   */
  public function provider(string $id): ?SensitivePageProviderInterface {
    foreach ($this->providers as $provider) {
      if ($provider->id() === $id) {
        return $provider;
      }
    }
    return NULL;
  }

  /**
   * Returns the sensitive page a request is for, if any.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   A request.
   */
  public function fromRequest(Request $request): ?SensitivePage {
    if ($request->attributes->has(self::REQUEST_ATTRIBUTE)) {
      $page = $request->attributes->get(self::REQUEST_ATTRIBUTE);
      return $page instanceof SensitivePage ? $page : NULL;
    }
    if (!$request->attributes->has('_route')) {
      // Not routed yet; answer without caching the answer.
      return NULL;
    }
    $page = $this->fromRouteMatch(RouteMatch::createFromRequest($request));
    // FALSE caches "not a sensitive page".
    $request->attributes->set(self::REQUEST_ATTRIBUTE, $page ?? FALSE);
    return $page;
  }

  /**
   * Returns the sensitive page a route match is for, if any.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $route_match
   *   The route match.
   */
  public function fromRouteMatch(RouteMatchInterface $route_match): ?SensitivePage {
    if ($route_match->getRouteName() === NULL) {
      return NULL;
    }
    foreach ($this->providers as $provider) {
      $page = $provider->fromRouteMatch($route_match);
      if ($page !== NULL) {
        return $this->isExcluded($page->id) ? NULL : $this->finalize($page);
      }
    }
    return NULL;
  }

  /**
   * Returns every sensitive page.
   *
   * @return array<string, \Drupal\commerce_payment_page_integrity\Page\SensitivePage>
   *   Pages keyed by ID.
   */
  public function all(): array {
    if ($this->all !== NULL) {
      return $this->all;
    }
    $pages = [];
    foreach ($this->providers as $provider) {
      foreach ($provider->pages() as $page) {
        if (!isset($pages[$page->id]) && !$this->isExcluded($page->id)) {
          $pages[$page->id] = $this->finalize($page);
        }
      }
    }
    return $this->all = $pages;
  }

  /**
   * Returns one sensitive page by ID.
   *
   * @param string $id
   *   The page ID.
   */
  public function get(string $id): ?SensitivePage {
    return $this->all()[$id] ?? NULL;
  }

  /**
   * Returns the route parameters the check can supply.
   *
   * @return list<string>
   *   Parameter names.
   */
  public function probeParameters(): array {
    $names = self::ENGINE_PARAMETERS;
    foreach ($this->providers as $provider) {
      $names = array_merge($names, $provider->probeParameters());
    }
    return array_values(array_unique($names));
  }

  /**
   * Returns the cache tags of every decision.
   *
   * @return list<string>
   *   Cache tags.
   */
  public function cacheTags(): array {
    $tags = ['config:commerce_payment_page_integrity.settings'];
    foreach ($this->providers as $provider) {
      $tags = array_merge($tags, $provider->cacheTags());
    }
    return array_values(array_unique($tags));
  }

  /**
   * Forgets pages collected during this request.
   */
  public function reset(): void {
    $this->all = NULL;
  }

  /**
   * Whether a page ID is excluded in the settings.
   *
   * @param string $id
   *   The page ID.
   */
  protected function isExcluded(string $id): bool {
    return in_array($id, (array) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('pages.excluded'), TRUE);
  }

  /**
   * Marks a page the check cannot fill the parameters of as not checked.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page from its provider.
   */
  protected function finalize(SensitivePage $page): SensitivePage {
    if ($page->probeable && array_diff($page->requiredParameters, $this->probeParameters())) {
      return $page->withoutProbe("The check cannot fill in this route's parameters, so the page is covered by customer page views and violation reports only.");
    }
    return $page;
  }

}
