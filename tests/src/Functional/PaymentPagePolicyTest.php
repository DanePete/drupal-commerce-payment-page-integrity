<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\Tests\commerce_payment_page_integrity\Traits\CheckoutSetupTrait;
use Drupal\Tests\WaitTerminateTestTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what payment page responses carry in each mode.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class PaymentPagePolicyTest extends BrowserTestBase {

  use CheckoutSetupTrait;
  use WaitTerminateTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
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
   * The customer.
   */
  protected UserInterface $customer;

  /**
   * The inline script the test module adds.
   */
  protected const string INLINE = "window.cppiInlineRan = true;";

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setWaitForTerminate();
    $this->setUpShop();
    $this->config('commerce_payment_page_integrity.settings')->set('inventory.observe_interval', 0)->save();
    $this->container->get('state')->set('commerce_payment_page_integrity_test.libraries', [
      'authorized',
      'unauthorized',
      'external',
    ]);
    $this->container->get('state')->set('commerce_payment_page_integrity_test.inline', self::INLINE);
    $customer = $this->drupalCreateUser(['access checkout']);
    $this->customer = $customer;
    $this->drupalLogin($customer);
  }

  /**
   * Walks a payment page through inventory, report-only and enforce.
   */
  public function testModes(): void {
    $order = $this->createCart($this->customer);
    $review = Url::fromRoute('commerce_checkout.form', ['commerce_order' => $order->id(), 'step' => 'review']);

    // Inventory mode: no policy, scripts served one by one, inventoried after
    // the response.
    $this->drupalGet($review);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertNull($this->getSession()->getResponseHeader('Content-Security-Policy'));
    $this->assertNull($this->getSession()->getResponseHeader('Content-Security-Policy-Report-Only'));
    $this->assertSession()->elementExists('css', 'script[src*="commerce_payment_page_integrity_test/js/authorized.js"]');
    $this->assertSession()->elementNotExists('css', 'script[src*="/files/js/js_"]');
    // A payment page is never stored by the anonymous page cache and never
    // reused by shared caches.
    $this->assertStringContainsString('no-cache', (string) $this->getSession()->getResponseHeader('Cache-Control'));
    $this->assertStringContainsString('private', (string) $this->getSession()->getResponseHeader('Cache-Control'));

    $inventory = $this->container->get(ScriptInventory::class);
    $records = [];
    foreach ($inventory->list([], NULL) as $record) {
      $records[$record->type->value . ':' . $record->identifier] = $record;
    }
    $authorized_path = $this->getModulePath('commerce_payment_page_integrity_test') . '/js/authorized.js';
    $unauthorized_path = $this->getModulePath('commerce_payment_page_integrity_test') . '/js/unauthorized.js';
    $inline_hash = Integrity::hash(self::INLINE);
    $this->assertArrayHasKey('file:' . $authorized_path, $records);
    $this->assertArrayHasKey('file:' . $unauthorized_path, $records);
    $this->assertArrayHasKey('external:https://cdn.example.test/pay/v1/pay.js', $records);
    $this->assertArrayHasKey('inline:' . $inline_hash, $records);
    $this->assertArrayHasKey('file:core/misc/drupal.js', $records);
    $this->assertSame(ScriptStatus::Pending, $records['file:' . $authorized_path]->status);
    $this->assertSame(Integrity::hash((string) file_get_contents(DRUPAL_ROOT . '/' . $authorized_path)), $records['file:' . $authorized_path]->currentHash);
    $this->assertSame(['commerce_payment_page_integrity_test/authorized'], $records['file:' . $authorized_path]->libraries);
    $this->assertContains('checkout.default.review', array_column($inventory->pagesFor($records['file:' . $authorized_path]->id), 'page_id'));

    // Authorize everything except the stand-in skimmer.
    $admin = $this->drupalCreateUser();
    foreach ($records as $key => $record) {
      if ($key !== 'file:' . $unauthorized_path) {
        $inventory->authorize($record->id, 'Needed for the made-up checkout under test.', $admin);
      }
    }

    // Report-only.
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'report_only')->save();
    $this->drupalGet($review);
    $headers = array_change_key_case($this->getSession()->getResponseHeaders());
    $this->assertArrayNotHasKey('content-security-policy', $headers);
    $report_only = array_values(array_map('strval', (array) ($headers['content-security-policy-report-only'] ?? [])));
    $this->assertCount(2, $report_only, 'The primary policy and the companion policy are both sent.');
    [$primary, $companion] = str_contains($report_only[0], "'strict-dynamic'") ? $report_only : array_reverse($report_only);
    $this->assertMatchesRegularExpression("/script-src 'nonce-[A-Za-z0-9_-]{22}' 'strict-dynamic' /", $primary);
    $this->assertStringContainsString("'" . $inline_hash . "'", $primary);
    $this->assertStringContainsString('https://cdn.example.test', $primary);
    $this->assertStringContainsString("object-src 'none'", $primary);
    $this->assertStringContainsString("base-uri 'self'", $primary);
    $this->assertStringContainsString('report-uri ' . $this->baseUrl . '/payment-page-integrity/report/checkout.default.review/', $primary);
    // Plain http: the Reporting API is not used.
    $this->assertStringNotContainsString('report-to', $primary);
    $this->assertStringNotContainsString("'strict-dynamic'", $companion);
    $this->assertDoesNotMatchRegularExpression("/script-src [^;]*'self'/", $primary, "'self' would allow any script on the site, an uploaded one included.");
    $this->assertDoesNotMatchRegularExpression("/script-src [^;]*'self'/", $companion);
    $this->assertStringContainsString($this->baseUrl . '/core/misc/', $companion, 'The directories of authorized local files are listed instead.');

    $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9_-]{22})'/", $primary, $matches));
    $nonce = $matches[1];
    $authorized = $this->assertSession()->elementExists('css', 'script[src*="js/authorized.js"]');
    $this->assertSame($nonce, $authorized->getAttribute('nonce'), 'The authorized script carries the response nonce.');
    $this->assertMatchesRegularExpression('/^sha384-/', (string) $authorized->getAttribute('integrity'), 'Local scripts are pinned with Subresource Integrity.');
    $unauthorized = $this->assertSession()->elementExists('css', 'script[src*="js/unauthorized.js"]');
    $this->assertNull($unauthorized->getAttribute('nonce'), 'The unauthorized script gets no nonce, so the policy reports it.');
    $external = $this->assertSession()->elementExists('css', 'script[src="https://cdn.example.test/pay/v1/pay.js"]');
    $this->assertSame($nonce, $external->getAttribute('nonce'));
    $this->assertNull($external->getAttribute('integrity'), 'External scripts are not pinned unless the reviewer chose to.');

    // A new response has a new nonce.
    $this->drupalGet($review);
    $again = (string) $this->getSession()->getResponseHeader('Content-Security-Policy-Report-Only');
    $this->assertStringNotContainsString("'nonce-" . $nonce . "'", $again);

    // Enforce.
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $this->drupalGet($review);
    $enforced = (string) $this->getSession()->getResponseHeader('Content-Security-Policy');
    $this->assertStringContainsString("'strict-dynamic'", $enforced);
    $this->assertStringContainsString('report-uri ', $enforced);
    $companion = (string) $this->getSession()->getResponseHeader('Content-Security-Policy-Report-Only');
    $this->assertStringNotContainsString("'strict-dynamic'", $companion);

    // Pages that are not payment pages carry nothing from this module.
    $this->drupalGet(Url::fromRoute('commerce_cart.page'));
    $this->assertNull($this->getSession()->getResponseHeader('Content-Security-Policy'));
    $this->drupalGet('<front>');
    $this->assertNull($this->getSession()->getResponseHeader('Content-Security-Policy'));
    $this->assertSession()->elementNotExists('css', 'script[nonce]');
  }

  /**
   * A file changed after authorization keeps its authorized integrity value.
   *
   * The integrity attribute carries the hash that was authorized, never one
   * computed from the file as it is now, so a browser refuses a modified file
   * whatever else happens.
   */
  public function testChangedScriptAction(): void {
    $order = $this->createCart($this->customer);
    $review = Url::fromRoute('commerce_checkout.form', ['commerce_order' => $order->id(), 'step' => 'review']);
    $this->drupalGet($review);
    $inventory = $this->container->get(ScriptInventory::class);
    $admin = $this->drupalCreateUser();
    $path = $this->getModulePath('commerce_payment_page_integrity_test') . '/js/authorized.js';
    $record = $inventory->loadByKey(ObservedScript::keyFor(ScriptType::File, $path));
    $this->assertNotNull($record);
    $on_disk = Integrity::hash((string) file_get_contents(DRUPAL_ROOT . '/' . $path));
    $inventory->authorize($record->id, 'Needed for the made-up checkout under test.', $admin);

    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $this->drupalGet($review);
    $script = $this->assertSession()->elementExists('css', 'script[src*="js/authorized.js"]');
    $this->assertSame($on_disk, $script->getAttribute('integrity'));
    $this->assertNotNull($script->getAttribute('nonce'));

    // Pretend the file was modified on the server after it was authorized.
    $authorized = 'sha384-' . str_repeat('A', 64);
    \Drupal::database()->update('cppi_script')->fields(['authorized_hash' => $authorized])->condition('id', $record->id)->execute();
    \Drupal::service('cache_tags.invalidator')->invalidateTags([ScriptInventory::CACHE_TAG]);

    // By default it is blocked until someone re-authorizes it.
    $this->assertSame('block', $this->config('commerce_payment_page_integrity.settings')->get('policy.changed_script_action'));
    $this->drupalGet($review);
    $script = $this->assertSession()->elementExists('css', 'script[src*="js/authorized.js"]');
    $this->assertNull($script->getAttribute('nonce'), 'A changed file loses its nonce.');
    $this->assertSame($authorized, $script->getAttribute('integrity'), 'The integrity value is the authorized one, not the modified file\'s.');

    // Choosing to keep serving changed files keeps the nonce, but the pinned
    // integrity value still makes browsers refuse the modified bytes.
    $this->config('commerce_payment_page_integrity.settings')->set('policy.changed_script_action', 'allow')->save();
    $this->drupalGet($review);
    $script = $this->assertSession()->elementExists('css', 'script[src*="js/authorized.js"]');
    $this->assertNotNull($script->getAttribute('nonce'));
    $this->assertSame($authorized, $script->getAttribute('integrity'));
  }

}
