<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Page;

use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\user\UserInterface;

/**
 * Defines which pages are sensitive, and how the check can reach them.
 *
 * This is the boundary between the engine (inventory, authorization, policy,
 * change detection, evidence) and the application that knows its pages. The
 * Commerce integration implements it for checkout steps; a module protecting
 * other pages (a patient intake form, an account page under a data residency
 * policy) implements it the same way and tags its service
 * "commerce_payment_page_integrity.sensitive_page_provider".
 *
 * Implementations must be cheap in fromRouteMatch(), which runs on every
 * request, and must not change state there.
 */
interface SensitivePageProviderInterface {

  /**
   * Returns the provider ID, used in page IDs and for ordering.
   */
  public function id(): string;

  /**
   * Returns every page this provider defines.
   *
   * @return array<string, \Drupal\commerce_payment_page_integrity\Page\SensitivePage>
   *   Pages keyed by page ID.
   */
  public function pages(): array;

  /**
   * Returns the page a routed request is for, if this provider defines it.
   *
   * @param \Drupal\Core\Routing\RouteMatchInterface $route_match
   *   The route match, with parameters upcast.
   */
  public function fromRouteMatch(RouteMatchInterface $route_match): ?SensitivePage;

  /**
   * Returns the cache tags pages() and fromRouteMatch() depend on.
   *
   * @return list<string>
   *   Cache tags.
   */
  public function cacheTags(): array;

  /**
   * Returns the route parameters this provider can supply to the check.
   *
   * For example "commerce_order" for a provider that can create a cart. The
   * engine itself supplies "user" (the probe account).
   *
   * @return list<string>
   *   Parameter names.
   */
  public function probeParameters(): array;

  /**
   * Prepares the state the check needs to request this provider's pages.
   *
   * @param \Drupal\user\UserInterface $account
   *   The probe account.
   * @param list<\Drupal\commerce_payment_page_integrity\Page\SensitivePage> $pages
   *   The pages about to be requested, from any provider.
   *
   * @return array<string, mixed>
   *   Route parameter values, keyed by the names in probeParameters(), plus
   *   anything the provider needs later (keys starting with "_" are never
   *   used as route parameters).
   *
   * @throws \RuntimeException
   *   When the check cannot be prepared; the message is shown to admins.
   */
  public function prepareProbe(UserInterface $account, array $pages): array;

  /**
   * Returns how the check should request one of this provider's pages.
   *
   * A page can need more than one request to be seen as customers see it,
   * for example once with each payment gateway selected, because a gateway
   * renders its card form only when it is selected. Each entry is one such
   * variant. A variant the check must not request carries the reason in
   * "skip"; the page is then reported as checked only in part, never as OK.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param array<string, mixed> $prepared
   *   What prepareProbe() returned.
   *
   * @return list<array{variant: string, label: string, skip: \Stringable|string|null, parameters: array<string, int|string>}>
   *   At least one variant. "parameters" override route parameters for it.
   */
  public function probePlan(SensitivePage $page, array $prepared): array;

  /**
   * Sets up the probe state for one variant, just before its request.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param string $variant
   *   The variant, from probePlan().
   * @param array<string, mixed> $prepared
   *   What prepareProbe() returned.
   */
  public function prepareVariant(SensitivePage $page, string $variant, array $prepared): void;

  /**
   * Says whether what the check received is the whole page.
   *
   * For example, whether the payment form that should render for the
   * variant's gateway is in the page. The engine reports the page as checked
   * only in part when this returns a reason.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param string $variant
   *   The variant.
   * @param string $html
   *   The page as received.
   * @param array<string, mixed> $prepared
   *   What prepareProbe() returned.
   *
   * @return \Stringable|string|null
   *   Why the page is incomplete, or NULL when it is complete.
   */
  public function verifyProbe(SensitivePage $page, string $variant, string $html, array $prepared): \Stringable|string|null;

  /**
   * Removes what prepareProbe() created.
   *
   * @param \Drupal\user\UserInterface $account
   *   The probe account.
   * @param array<string, mixed> $parameters
   *   The values prepareProbe() returned.
   */
  public function finishProbe(UserInterface $account, array $parameters): void;

  /**
   * Removes anything a failed or interrupted check left behind.
   *
   * @param \Drupal\user\UserInterface $account
   *   The probe account.
   * @param bool $everything
   *   TRUE to remove all of it regardless of age, as on uninstall.
   */
  public function cleanupProbe(UserInterface $account, bool $everything): void;

  /**
   * Returns status report entries about this provider's configuration.
   *
   * @return array<string, array<string, mixed>>
   *   Entries in the hook_runtime_requirements() format.
   */
  public function requirements(): array;

}
