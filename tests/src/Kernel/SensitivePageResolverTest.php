<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_checkout\Entity\CheckoutFlow;
use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment_page_integrity\Commerce\CheckoutPageProvider;
use Drupal\commerce_payment_page_integrity\Page\RoutePageProvider;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageProviderInterface;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Routing\Route;

/**
 * Tests which pages are sensitive, through the provider interface.
 */
#[CoversClass(SensitivePageResolver::class)]
#[CoversClass(SensitivePage::class)]
#[CoversClass(CheckoutPageProvider::class)]
#[CoversClass(RoutePageProvider::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class SensitivePageResolverTest extends IntegrityKernelTestBase {

  /**
   * Returns a fresh resolver, as a new request would get.
   */
  protected function resolver(): SensitivePageResolver {
    $this->container()->get('kernel')->resetContainer();
    $container = $this->container()->get('kernel')->getContainer();
    assert($container instanceof ContainerBuilder);
    $this->container = $container;
    return $this->container()->get(SensitivePageResolver::class);
  }

  /**
   * A flow that collects payment on a step of its own is detected.
   */
  public function testPaneDetection(): void {
    CheckoutFlow::create([
      'id' => 'express',
      'label' => 'Express',
      'plugin' => 'multistep_default',
      'configuration' => [
        'panes' => [
          'payment_information' => ['step' => 'login', 'weight' => 0],
          'review' => ['step' => '_disabled', 'weight' => 1],
          'payment_process' => ['step' => 'payment', 'weight' => 2],
        ],
      ],
    ])->save();
    $pages = $this->resolver()->all();
    $this->assertArrayHasKey('checkout.express.login', $pages, 'The step holding the payment pane is a payment page.');
    $this->assertArrayHasKey('checkout.express.review', $pages, 'Listed steps are payment pages in every flow.');
    $this->assertSame(['step' => 'login'], $pages['checkout.express.login']->routeParameters);
    $this->assertSame(['commerce_order'], $pages['checkout.express.login']->requiredParameters);
    $this->assertSame('checkout', $pages['checkout.express.login']->provider);

    $this->config('commerce_payment_page_integrity.settings')
      ->set('commerce.detect_payment_panes', FALSE)
      ->set('commerce.checkout_steps', ['review'])
      ->set('pages.excluded', ['checkout.express.review'])
      ->save();
    $pages = $this->resolver()->all();
    $this->assertArrayNotHasKey('checkout.express.login', $pages);
    $this->assertArrayNotHasKey('checkout.express.review', $pages, 'Excluded pages are never sensitive.');
    $this->assertArrayHasKey('checkout.default.review', $pages);
    $this->assertArrayNotHasKey('checkout.default.order_information', $pages);
  }

  /**
   * Marked routes: probeable only when the check can fill them in.
   */
  public function testRoutes(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('pages.routes', [
      'user.page',
      'entity.user.canonical',
      'entity.node.canonical',
      'user.login.http',
      'no.such.route',
    ])->save();
    $pages = $this->resolver()->all();
    $this->assertTrue($pages['route.user.page']->probeable);
    $this->assertTrue($pages['route.entity.user.canonical']->probeable, 'The engine supplies the probe account as {user}.');
    $this->assertFalse(isset($pages['route.entity.node.canonical']), 'Routes of modules that are not installed do not exist.');
    $this->assertFalse($pages['route.user.login.http']->probeable, 'A POST-only route cannot be requested.');
    $this->assertArrayNotHasKey('route.no.such.route', $pages);
  }

  /**
   * Requests resolve to their page, and only routed requests are cached.
   */
  public function testFromRouteMatch(): void {
    $customer = $this->createUser();
    assert($customer instanceof UserInterface);
    $order = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'uid' => $customer->id(),
      'cart' => TRUE,
    ]);
    $order->save();
    $resolver = $this->resolver();
    $route = new Route('/checkout/{commerce_order}/{step}');
    $match = new RouteMatch('commerce_checkout.form', $route, ['commerce_order' => $order, 'step' => 'review'], [
      'commerce_order' => (string) $order->id(),
      'step' => 'review',
    ]);
    $this->assertSame('checkout.default.review', $resolver->fromRouteMatch($match)?->id, 'An order without a stored flow resolves it without saving.');
    $this->assertTrue($order->get('checkout_flow')->isEmpty(), 'Resolving a page never writes to the order.');

    $match = new RouteMatch('commerce_checkout.form', $route, ['commerce_order' => $order, 'step' => 'complete'], [
      'commerce_order' => (string) $order->id(),
      'step' => 'complete',
    ]);
    $this->assertNull($resolver->fromRouteMatch($match));
    $match = new RouteMatch('commerce_checkout.form', $route, ['commerce_order' => $order], ['commerce_order' => (string) $order->id()]);
    $this->assertNull($resolver->fromRouteMatch($match), 'Without a step the controller redirects; nothing to protect yet.');
  }

  /**
   * Other modules can define sensitive pages without Commerce.
   */
  public function testCustomProvider(): void {
    $provider = new class() implements SensitivePageProviderInterface {

      /**
       * {@inheritdoc}
       */
      public function id(): string {
        return 'patient_portal';
      }

      /**
       * {@inheritdoc}
       */
      public function pages(): array {
        $page = new SensitivePage('patient_portal.intake', 'Patient intake form', 'user.page', [], [], TRUE, '', 'patient_portal');
        return [$page->id => $page];
      }

      /**
       * {@inheritdoc}
       */
      public function fromRouteMatch(RouteMatchInterface $route_match): ?SensitivePage {
        return $route_match->getRouteName() === 'user.page' ? $this->pages()['patient_portal.intake'] : NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function cacheTags(): array {
        return ['config:patient_portal.settings'];
      }

      /**
       * {@inheritdoc}
       */
      public function probeParameters(): array {
        return ['patient'];
      }

      /**
       * {@inheritdoc}
       */
      public function prepareProbe(UserInterface $account, array $pages): array {
        return ['patient' => 7];
      }

      /**
       * {@inheritdoc}
       */
      public function probePlan(SensitivePage $page, array $prepared): array {
        return [['variant' => '', 'label' => '', 'skip' => NULL, 'parameters' => ['patient' => 7]]];
      }

      /**
       * {@inheritdoc}
       */
      public function prepareVariant(SensitivePage $page, string $variant, array $prepared): void {}

      /**
       * {@inheritdoc}
       */
      public function verifyProbe(SensitivePage $page, string $variant, string $html, array $prepared): \Stringable|string|null {
        return NULL;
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

    };
    $resolver = $this->resolver();
    $resolver->addProvider($provider);
    $this->assertSame('patient_portal.intake', $resolver->get('patient_portal.intake')?->id);
    $this->assertContains('patient', $resolver->probeParameters());
    $this->assertContains('config:patient_portal.settings', $resolver->cacheTags());
    $match = new RouteMatch('user.page', new Route('/user'));
    $this->assertSame('patient_portal.intake', $resolver->fromRouteMatch($match)?->id);

    // An ID that would break URL paths is refused.
    $this->expectException(\InvalidArgumentException::class);
    new SensitivePage('Patient Portal/Intake', 'x', 'user.page');
  }

}
