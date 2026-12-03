<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests access to every route of the module.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class AccessTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'commerce_product',
    'commerce_cart',
    'commerce_checkout',
    'commerce_payment',
    'commerce_payment_page_integrity',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Each permission gives exactly what it says, and nothing is open.
   */
  public function testRouteAccess(): void {
    $page = new SensitivePage('checkout.default.review', 'Default checkout: Review', 'commerce_checkout.form', ['step' => 'review'], ['commerce_order']);
    $inventory = $this->container->get(ScriptInventory::class);
    $inventory->recordObservation($page, [new ObservedScript(ScriptType::File, 'core/misc/drupal.js', 'sha384-' . str_repeat('A', 64))], 'live');
    $script_id = $inventory->list([], NULL)[0]->id;
    $alert_id = $this->container->get(AlertManager::class)->raise('violation', 'x', AlertSeverity::Warning, 'Blocked', [], $page->id, NULL);

    $view_routes = [
      Url::fromRoute('commerce_payment_page_integrity.overview'),
      Url::fromRoute('commerce_payment_page_integrity.scripts'),
      Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $script_id]),
      Url::fromRoute('commerce_payment_page_integrity.pages'),
      Url::fromRoute('commerce_payment_page_integrity.page', ['page_id' => 'checkout.default.review']),
      Url::fromRoute('commerce_payment_page_integrity.alerts'),
      Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => $alert_id]),
      Url::fromRoute('commerce_payment_page_integrity.violations'),
      Url::fromRoute('commerce_payment_page_integrity.history'),
      Url::fromRoute('commerce_payment_page_integrity.export'),
    ];
    $authorize_routes = [Url::fromRoute('commerce_payment_page_integrity.script_add')];
    $respond_routes = [Url::fromRoute('commerce_payment_page_integrity.run_check')];
    $admin_routes = [Url::fromRoute('commerce_payment_page_integrity.settings')];
    $all = array_merge($view_routes, $authorize_routes, $respond_routes, $admin_routes);

    $expect = function (array $allowed, array $urls): void {
      foreach ($urls as $url) {
        $this->drupalGet($url);
        $this->assertSession()->statusCodeEquals(in_array($url, $allowed, TRUE) ? 200 : 403);
      }
    };

    // Anonymous and authenticated users without permissions get nothing.
    $expect([], $all);
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'access commerce administration pages']));
    $expect([], $all);

    $this->drupalLogin($this->drupalCreateUser(['view payment page integrity']));
    $expect($view_routes, $all);
    $this->assertSession()->pageTextNotContains('Decision');

    // Downloading writes the history, so a download link carries a token: a
    // page elsewhere cannot make a reader's browser record an export.
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.export_download', [
      'dataset' => 'inventory',
      'format' => 'csv',
    ]));
    $this->assertSession()->statusCodeEquals(403);
    $this->assertSame([], $this->container->get(EventLog::class)->load(['type' => 'evidence_exported'], 10), 'A download without the token records nothing.');
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.export'));
    $this->clickLink('CSV of inventory');
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.export'));
    $this->clickLink('JSON of all');
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalLogin($this->drupalCreateUser(['view payment page integrity', 'authorize payment page scripts']));
    $expect(array_merge($view_routes, $authorize_routes), $all);

    $this->drupalLogin($this->drupalCreateUser([
      'view payment page integrity',
      'respond to payment page integrity alerts',
    ]));
    $expect(array_merge($view_routes, $respond_routes), $all);

    $this->drupalLogin($this->drupalCreateUser(['administer payment page integrity']));
    $expect(array_merge($respond_routes, $admin_routes), $all);

    // Unknown IDs are not found rather than errors.
    $this->drupalLogin($this->drupalCreateUser(['view payment page integrity']));
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => 99999]));
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => 99999]));
    $this->assertSession()->statusCodeEquals(404);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.page', ['page_id' => 'checkout.none.none']));
    $this->assertSession()->statusCodeEquals(404);
    // Without the download token the request is refused before the dataset
    // is looked at.
    $this->drupalGet('/admin/commerce/config/payment/page-integrity/export/all/csv');
    $this->assertSession()->statusCodeEquals(403);

    // The report endpoint takes POST only, from anyone.
    $this->drupalLogout();
    $this->drupalGet('/payment-page-integrity/report/checkout.default.review/' . str_repeat('a', 32));
    $this->assertSession()->statusCodeEquals(405);
  }

  /**
   * The restricted permissions are marked as such.
   */
  public function testPermissionsRestricted(): void {
    $permissions = $this->container->get('user.permissions')->getPermissions();
    foreach ([
      'authorize payment page scripts',
      'respond to payment page integrity alerts',
      'administer payment page integrity',
    ] as $permission) {
      $this->assertTrue($permissions[$permission]['restrict access'] ?? FALSE, $permission . ' is restricted.');
    }
    $this->assertFalse($permissions['view payment page integrity']['restrict access'] ?? FALSE);
  }

}
