<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\commerce_payment_page_integrity\Traits\CheckoutSetupTrait;
use Drupal\Tests\WaitTerminateTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the policy is merged into the csp module's policy.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class CspModuleIntegrationTest extends BrowserTestBase {

  use CheckoutSetupTrait;
  use WaitTerminateTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'csp',
    'commerce_product',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
    'commerce_payment_page_integrity',
    'commerce_payment_page_integrity_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * One policy per disposition, carrying both modules' rules.
   */
  public function testMerge(): void {
    $this->setWaitForTerminate();
    $this->setUpShop();
    $this->config('commerce_payment_page_integrity.settings')->set('inventory.observe_interval', 0)->save();
    $customer = $this->drupalCreateUser(['access checkout']);
    $this->drupalLogin($customer);
    $order = $this->createCart($customer);
    $review = Url::fromRoute('commerce_checkout.form', ['commerce_order' => $order->id(), 'step' => 'review']);
    $this->drupalGet($review);
    $inventory = $this->container->get(ScriptInventory::class);
    foreach ($inventory->list([], NULL) as $record) {
      $inventory->authorize($record->id, 'Part of the made-up checkout.', $customer);
    }

    // Report-only: merged into the csp module's report-only policy.
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'report_only')->save();
    $this->drupalGet($review);
    $headers = $this->headers();
    $this->assertCount(1, $headers['content-security-policy'], 'The csp module still sends its own enforced policy.');
    $this->assertStringContainsString("'unsafe-inline'", $headers['content-security-policy'][0], 'Its enforced policy is untouched.');
    $this->assertCount(2, $headers['content-security-policy-report-only'], "The csp module's report-only policy, merged, and the companion.");
    $merged = str_contains($headers['content-security-policy-report-only'][0], "'strict-dynamic'") ? $headers['content-security-policy-report-only'][0] : $headers['content-security-policy-report-only'][1];
    $this->assertMatchesRegularExpression("/script-src 'nonce-[A-Za-z0-9_+\/=-]+' 'strict-dynamic'/", $merged);
    $this->assertStringContainsString("style-src 'self' 'report-sample'", $merged, "The csp module's other directives are kept.");
    $this->assertStringContainsString('frame-ancestors', $merged);
    $this->assertStringContainsString('/payment-page-integrity/report/checkout.default.review/', $merged);
    $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $merged, $matches));
    $this->assertSame($matches[1], $this->assertSession()->elementExists('css', 'script[src*="core/misc/drupal.js"]')->getAttribute('nonce'), "The csp module's nonce is the one used.");

    // Enforce: merged into the csp module's enforced policy.
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $this->drupalGet($review);
    $headers = $this->headers();
    $this->assertCount(1, $headers['content-security-policy']);
    $this->assertStringContainsString("'strict-dynamic'", $headers['content-security-policy'][0]);
    $this->assertStringNotContainsString("script-src * 'unsafe-inline'", $headers['content-security-policy'][0], "The loose script rule is replaced on payment pages.");

    // The csp module's enforced policy is off: this module sends its own.
    $this->config('csp.settings')->set('enforce.enable', FALSE)->save();
    $this->drupalGet($review);
    $headers = $this->headers();
    $this->assertCount(1, $headers['content-security-policy']);
    $this->assertStringContainsString("'strict-dynamic'", $headers['content-security-policy'][0]);
    $this->assertStringNotContainsString('style-src', $headers['content-security-policy'][0]);

    // Other pages keep the csp module's policy as it is.
    $this->config('csp.settings')->set('enforce.enable', TRUE)->save();
    $this->drupalGet('<front>');
    $headers = $this->headers();
    $this->assertStringNotContainsString("'strict-dynamic'", implode(' ', $headers['content-security-policy'] ?? []));
    $this->assertCount(1, $headers['content-security-policy-report-only']);
  }

  /**
   * Returns the response headers, names lowercased, each a list of values.
   *
   * @return array<string, list<string>>
   *   The headers.
   */
  protected function headers(): array {
    $headers = [];
    foreach ($this->getSession()->getResponseHeaders() as $name => $values) {
      $headers[strtolower((string) $name)] = array_values(array_map('strval', (array) $values));
    }
    return $headers;
  }

}
