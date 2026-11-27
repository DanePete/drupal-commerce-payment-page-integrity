<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A payment page is never served from a cache, so its nonce is never reused.
 *
 * Drupal's anonymous page cache ignores max-age, so without the kill switch a
 * guest's second view of a payment page would replay the first response's
 * nonce to everyone.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class PageCacheTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'page_cache',
    'dynamic_page_cache',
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
   * Two guest views get two responses, each with its own matching nonce.
   */
  public function testNeverCached(): void {
    $this->config('system.performance')->set('cache.page.max_age', 300)->save();
    $this->config('commerce_payment_page_integrity.settings')
      ->set('pages.routes', ['commerce_payment_page_integrity_test.pay'])
      ->set('mode', 'report_only')
      ->save();
    $page = Url::fromRoute('commerce_payment_page_integrity_test.pay');
    // Authorize the page's script, so that it carries the nonce.
    $path = $this->getModulePath('commerce_payment_page_integrity_test') . '/js/authorized.js';
    $sensitive = new SensitivePage('route.commerce_payment_page_integrity_test.pay', 'Pay', 'commerce_payment_page_integrity_test.pay');
    $inventory = $this->container->get(ScriptInventory::class);
    $inventory->recordObservation($sensitive, [new ObservedScript(ScriptType::File, $path, Integrity::hash((string) file_get_contents(DRUPAL_ROOT . '/' . $path)))], 'live');
    $record = $inventory->loadByKey(ObservedScript::keyFor(ScriptType::File, $path));
    $this->assertNotNull($record);
    $inventory->authorize($record->id, 'Part of the made-up payment page.', $this->drupalCreateUser());

    $nonces = [];
    for ($view = 1; $view <= 3; $view++) {
      $this->drupalGet($page);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), 'View ' . $view . ' did not come from the page cache.');
      $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Dynamic-Cache'), 'View ' . $view . ' did not come from the dynamic page cache.');
      $policy = (string) $this->getSession()->getResponseHeader('Content-Security-Policy-Report-Only');
      $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9_-]{22})'/", $policy, $matches));
      $script = $this->assertSession()->elementExists('css', 'script[src*="js/authorized.js"]');
      $this->assertSame($matches[1], $script->getAttribute('nonce'), 'The page carries the nonce of its own header.');
      $nonces[] = $matches[1];
    }
    $this->assertCount(3, array_unique($nonces), 'Every view has a new nonce.');

    // The same route is cached as usual once it is no longer a payment page.
    $this->config('commerce_payment_page_integrity.settings')->set('pages.routes', [])->save();
    $this->drupalGet($page);
    $this->drupalGet($page);
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), 'The test does see the page cache work.');
  }

}
