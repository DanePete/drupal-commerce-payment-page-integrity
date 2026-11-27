<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment_page_integrity\Authentication\ProbeAuthenticationProvider;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeToken;
use Drupal\commerce_payment_page_integrity\PageCache\DisallowProbeRequests;
use Drupal\Core\PageCache\RequestPolicyInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the scheduled check's credential and where it is accepted.
 */
#[CoversClass(ProbeAuthenticationProvider::class)]
#[CoversClass(ProbeAccount::class)]
#[CoversClass(DisallowProbeRequests::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ProbeAuthenticationTest extends IntegrityKernelTestBase {

  /**
   * The provider.
   */
  protected ProbeAuthenticationProvider $provider;

  /**
   * The probe account.
   */
  protected UserInterface $probe;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->provider = $this->container()->get('commerce_payment_page_integrity.authentication.probe');
    $this->probe = $this->container()->get(ProbeAccount::class)->ensure();
  }

  /**
   * Builds a GET request with the probe cookie.
   *
   * @param string $path
   *   The path.
   * @param string|null $token
   *   The cookie value, or NULL for a fresh valid token.
   * @param string $method
   *   The method.
   */
  protected function request(string $path, ?string $token = NULL, string $method = 'GET'): Request {
    $request = Request::create('https://shop.example.test' . $path, $method);
    $request->cookies->set(ProbeToken::cookieName(), $token ?? $this->container()->get(ProbeToken::class)->create($path));
    return $request;
  }

  /**
   * Routes a request to a checkout step of an order.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param \Drupal\commerce_order\Entity\Order $order
   *   The order.
   * @param string $step
   *   The step.
   */
  protected function routeToCheckout(Request $request, Order $order, string $step): Request {
    $route = $this->container()->get('router.route_provider')->getRouteByName('commerce_checkout.form');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'commerce_checkout.form');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request->attributes->set('commerce_order', $order);
    $request->attributes->set('step', $step);
    $request->attributes->set('_raw_variables', new InputBag([
      'commerce_order' => (string) $order->id(),
      'step' => $step,
    ]));
    return $request;
  }

  /**
   * The module account has no roles and is recorded as the module's own.
   */
  public function testProbeAccount(): void {
    $this->assertSame(['authenticated'], $this->probe->getRoles());
    $this->assertTrue($this->probe->isActive());
    $this->assertTrue($this->container()->get(ProbeAccount::class)->isModuleAccount());
    $this->assertSame($this->probe->id(), $this->container()->get(ProbeAccount::class)->ensure()->id(), 'The account is reused.');
  }

  /**
   * The credential applies narrowly and verifies strictly.
   */
  public function testAuthenticate(): void {
    $this->assertTrue($this->provider->applies($this->request('/checkout/1/review')));
    $this->assertFalse($this->provider->applies($this->request('/checkout/1/review', NULL, 'POST')), 'Never for state-changing methods.');
    $this->assertFalse($this->provider->applies(Request::create('https://shop.example.test/checkout/1/review')));

    $request = $this->request('/checkout/1/review');
    $account = $this->provider->authenticate($request);
    $this->assertSame($this->probe->id(), $account?->id());
    $this->assertTrue(ProbeAuthenticationProvider::isProbeRequest($request));

    $token = $this->container()->get(ProbeToken::class)->create('/checkout/1/review');
    $this->assertNotNull($this->provider->authenticate($this->request('/checkout/1/review', $token)));
    $replayed = $this->request('/checkout/1/review', $token);
    $this->assertNull($this->provider->authenticate($replayed), 'A replayed token is refused.');
    $this->assertFalse(ProbeAuthenticationProvider::isProbeRequest($replayed));
    $this->assertNull($this->provider->authenticate($this->request('/checkout/1/review', $this->container()->get(ProbeToken::class)->create('/user/1/edit'))), 'A token for another path is refused.');
    $this->assertNull($this->provider->authenticate($this->request('/checkout/1/review', str_repeat('a', 300))));

    $this->probe->block()->save();
    $this->assertNull($this->provider->authenticate($this->request('/checkout/1/review')), 'A blocked probe account cannot be used.');
  }

  /**
   * The credential is only accepted on pages the check may request.
   */
  public function testRouteFilter(): void {
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'uid' => $this->probe->id(),
      'cart' => TRUE,
      'checkout_flow' => 'default',
    ]);
    $order->save();
    $this->assertTrue($this->provider->appliesToRoutedRequest($this->routeToCheckout($this->request('/checkout/' . $order->id() . '/review'), $order, 'review'), TRUE));
    $this->assertFalse($this->provider->appliesToRoutedRequest($this->routeToCheckout($this->request('/checkout/' . $order->id() . '/payment'), $order, 'payment'), TRUE), 'Never on the step that processes payment.');
    $this->assertFalse($this->provider->appliesToRoutedRequest($this->routeToCheckout($this->request('/checkout/' . $order->id() . '/complete'), $order, 'complete'), TRUE), 'Never on a page that is not a payment page.');
  }

  /**
   * Probe requests bypass the anonymous page cache.
   */
  public function testPageCachePolicy(): void {
    $policy = new DisallowProbeRequests();
    $this->assertSame(RequestPolicyInterface::DENY, $policy->check($this->request('/checkout/1/review', 'anything')));
    $this->assertNull($policy->check(Request::create('https://shop.example.test/checkout/1/review')));
  }

}
