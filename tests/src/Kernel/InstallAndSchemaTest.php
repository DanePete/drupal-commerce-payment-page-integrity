<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment\Entity\PaymentGateway;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests installation, default configuration and its schema.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class InstallAndSchemaTest extends IntegrityKernelTestBase {

  /**
   * {@inheritdoc}
   *
   * @var list<string>
   */
  protected static $modules = ['commerce_payment_example'];

  /**
   * The default settings are valid against the schema and sensible.
   */
  public function testDefaultConfiguration(): void {
    $config = $this->config('commerce_payment_page_integrity.settings');
    // Strict schema checking is on in kernel tests, so installing the config
    // already proved it matches the schema; check the typed data too.
    $typed = $this->container()->get('config.typed')->createFromNameAndData('commerce_payment_page_integrity.settings', $config->getRawData());
    $this->assertCount(0, $typed->validate(), 'The default settings satisfy their constraints.');

    $this->assertSame('inventory', $config->get('mode'), 'A fresh install sends no policy until the inventory is reviewed.');
    $this->assertSame(86400, $config->get('monitor.interval'), 'The check runs daily, inside the weekly PCI DSS limit.');
    $this->assertContains('content-security-policy', $config->get('monitor.headers'));
    $this->assertContains('strict-transport-security', $config->get('monitor.headers'));
  }

  /**
   * Out-of-range values are refused by the schema constraints.
   */
  public function testConstraints(): void {
    $data = $this->config('commerce_payment_page_integrity.settings')->getRawData();
    $data['mode'] = 'audit';
    $data['reporting']['sample_percent'] = 0;
    $data['monitor']['interval'] = 60;
    // PCI DSS 10.5.1 keeps audit history for twelve months.
    $data['alerts']['retention_days'] = 30;
    $violations = $this->container()->get('config.typed')->createFromNameAndData('commerce_payment_page_integrity.settings', $data)->validate();
    $paths = [];
    foreach ($violations as $violation) {
      $paths[] = $violation->getPropertyPath();
    }
    sort($paths);
    $this->assertSame(['alerts.retention_days', 'mode', 'monitor.interval', 'reporting.sample_percent'], $paths);
  }

  /**
   * The default checkout flow yields the expected payment pages.
   */
  public function testDefaultPaymentPages(): void {
    $resolver = $this->container()->get(SensitivePageResolver::class);
    $pages = $resolver->all();
    $this->assertSame([
      'checkout.default.order_information',
      'checkout.default.review',
      'checkout.default.payment',
      'route.entity.commerce_payment_method.add_form',
    ], array_keys($pages));
    $this->assertTrue($pages['checkout.default.review']->probeable);
    $this->assertFalse($pages['checkout.default.payment']->probeable, 'The step that processes payment is never requested by the check.');
    $add_form = 'route.entity.commerce_payment_method.add_form';
    $this->assertFalse($pages[$add_form]->probeable, 'With no gateway that saves payment methods, the form for adding one is not checked.');
    $this->assertStringContainsString('No enabled payment gateway saves payment methods', $pages[$add_form]->probeNote);

    // A manual gateway saves nothing, and a disabled one is not offered.
    PaymentGateway::create(['id' => 'cash', 'label' => 'Cash', 'plugin' => 'manual'])->save();
    $onsite = PaymentGateway::create([
      'id' => 'onsite',
      'label' => 'Card',
      'plugin' => 'example_onsite',
      'status' => FALSE,
      'configuration' => ['api_key' => 'made-up-key', 'payment_method_types' => ['credit_card']],
    ]);
    $onsite->save();
    $resolver->reset();
    $this->assertFalse($resolver->get($add_form)?->probeable);

    $onsite->enable()->save();
    $resolver->reset();
    $page = $resolver->get($add_form);
    $this->assertNotNull($page, 'The form keeps its policy whether or not it is checked.');
    $this->assertTrue($page->probeable, 'The engine supplies the user parameter.');
  }

}
