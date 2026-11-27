<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\FunctionalJavascript;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\commerce_payment_page_integrity\Report\ViolationRecorder;
use Drupal\commerce_payment_page_integrity\Report\ViolationReport;
use Drupal\Core\Url;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Captures every admin screen, with data, at desktop and phone width.
 *
 * Used for the design review; it asserts that every screen renders without
 * errors and without a horizontal scroll at phone width. Screenshots are only
 * written when CPPI_SCREENSHOTS names a directory.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ScreenshotsTest extends WebDriverTestBase {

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
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'claro';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Claro leaves core in Drupal 12; Default Admin carries the screens there.
    $this->defaultTheme = is_dir(DRUPAL_ROOT . '/core/themes/claro') ? 'claro' : 'default_admin';
    parent::setUp();
  }

  /**
   * Seeds made-up data on every screen.
   *
   * @return array<string, int>
   *   IDs used in URLs.
   */
  protected function seed(): array {
    $page = new SensitivePage('checkout.default.review', 'Default checkout: Review', 'commerce_checkout.form', ['step' => 'review'], ['commerce_order']);
    $info = new SensitivePage('checkout.default.order_information', 'Default checkout: Order information', 'commerce_checkout.form', ['step' => 'order_information'], ['commerce_order']);
    $inventory = $this->container->get(ScriptInventory::class);
    $reviewer = $this->drupalCreateUser([], 'jane.reviewer');
    $scripts = [
      new ObservedScript(ScriptType::File, 'core/misc/drupal.js', Integrity::hash('drupal')),
      new ObservedScript(ScriptType::File, 'core/misc/ajax.js', Integrity::hash('ajax v1')),
      new ObservedScript(ScriptType::File, 'modules/contrib/commerce_payment_provider/js/commerce_payment_provider.checkout.form.js', Integrity::hash('form')),
      new ObservedScript(ScriptType::External, 'https://js.payments.example.test/v3/?advancedFraudSignals=false', Integrity::hash('sdk')),
      new ObservedScript(ScriptType::External, 'https://tags.example.test/gtm.js?id=GTM-ACME1'),
      new ObservedScript(ScriptType::Inline, Integrity::hash('window.dataLayer = window.dataLayer || [];'), Integrity::hash('window.dataLayer = window.dataLayer || [];'), 'window.dataLayer = window.dataLayer || []; dataLayer.push({event: "checkout", value: "[number removed]"});'),
    ];
    $inventory->recordObservation($page, $scripts, 'probe');
    $inventory->recordObservation($info, array_slice($scripts, 0, 4), 'live');
    $records = [];
    foreach ($inventory->list([], NULL) as $record) {
      $records[$record->identifier] = $record;
    }
    $inventory->authorize($records['core/misc/drupal.js']->id, 'Drupal core JavaScript: every behavior on the page depends on it.', $reviewer);
    $inventory->authorize($records['core/misc/ajax.js']->id, 'Drupal AJAX: payment method selection rebuilds the pane.', $reviewer);
    $inventory->authorize($records['https://js.payments.example.test/v3/?advancedFraudSignals=false']->id, 'Payment provider SDK that renders the card fields in its own iframe. Updated in place by the provider; covered by their AOC.', $reviewer, ['monitoring' => 'origin']);
    $inventory->reject($records['https://tags.example.test/gtm.js?id=GTM-ACME1']->id, 'Tag manager: can inject arbitrary scripts; not needed on payment pages.', $reviewer);
    $inventory->recordObservation($page, [$scripts[1]->withHash(Integrity::hash('ajax v2'))], 'probe');

    // The changed script and the violations raise their own alerts; only a
    // failed check, which needs a real run, is raised by hand.
    $alerts = $this->container->get(AlertManager::class);
    $alerts->raise('check_failed', 'scheduled_check', AlertSeverity::Critical, 'The payment page change and tamper check could not run: The storefront base URL is not configured.', [], NULL);
    $this->container->get(ViolationRecorder::class)->record($page, [
      new ViolationReport('script-src-elem', 'https://evil.example.test/collect.js', 'https://drupal.example.test/core/misc/drupal.js', 412, 9, 'enforce', '', '/checkout/12/review'),
      new ViolationReport('script-src-elem', 'inline', '', 1, 1, 'report', 'steal(document.querySelector("#card"))', '/checkout/12/review'),
      new ViolationReport('script-src-elem', 'chrome-extension', '', 0, 0, 'enforce', '', '/checkout/12/review'),
    ], 'https://drupal.example.test/');
    $alert = NULL;
    foreach ($alerts->list(['type' => 'violation'], NULL) as $row) {
      if (($row['details']['blocked'] ?? '') === 'https://evil.example.test/…') {
        $alert = (int) $row['id'];
      }
    }
    $this->assertNotNull($alert);
    $alerts->respond($alert, 'acknowledged', 'Investigating with the hosting provider.', $reviewer);
    $pages = $this->container->get(PageRepository::class);
    $received = [
      'content-security-policy' => ["script-src 'nonce-*' 'strict-dynamic'"],
      'x-frame-options' => ['SAMEORIGIN'],
    ];
    $pages->setBaseline($page->id, $page->label, $received + ['strict-transport-security' => ['max-age=31536000']], NULL);
    $pages->saveCheck($page->id, $page->label, 'changed', 200, 'Security headers differ from the baseline: strict-transport-security.', $received, []);
    return [
      'pending' => $records['modules/contrib/commerce_payment_provider/js/commerce_payment_provider.checkout.form.js']->id,
      'changed' => $records['core/misc/ajax.js']->id,
      'inline' => $records[Integrity::hash('window.dataLayer = window.dataLayer || [];')]->id,
      'alert' => $alert,
    ];
  }

  /**
   * Every screen renders and fits a phone screen in Claro.
   */
  public function testClaro(): void {
    if ($this->defaultTheme !== 'claro') {
      $this->markTestSkipped('Claro is not in Drupal 12 core; testDefaultAdmin covers the same screens there.');
    }
    $this->screens('claro');
  }

  /**
   * Every screen renders and fits a phone screen in core's Default Admin.
   */
  public function testDefaultAdmin(): void {
    $this->container->get('theme_installer')->install(['default_admin']);
    $this->config('system.theme')->set('admin', 'default_admin')->save();
    $this->screens('default_admin');
  }

  /**
   * Every screen renders and fits a phone screen in a right-to-left language.
   */
  public function testRightToLeft(): void {
    $this->container->get('module_installer')->install(['language']);
    ConfigurableLanguage::createFromLangcode('ar')->save();
    $this->config('system.site')->set('default_langcode', 'ar')->save();
    $this->config('language.negotiation')->set('url.prefixes', ['en' => 'en', 'ar' => ''])->save();
    $this->rebuildContainer();
    // Claro's table cue is checked on Claro; Default Admin has its own.
    $this->screens($this->defaultTheme === 'claro' ? 'claro-rtl' : 'default_admin');
    $this->assertSession()->elementAttributeContains('css', 'html', 'dir', 'rtl');
    // Paths and URLs keep reading left to right inside the right-to-left page.
    $this->assertSession()->elementExists('css', 'a.cppi-break[dir="ltr"]');
    $this->assertSession()->elementExists('css', 'code.cppi-excerpt-line[dir="ltr"]');
  }

  /**
   * Visits every screen at desktop and phone width.
   *
   * @param string $name
   *   A name for the screenshots.
   */
  protected function screens(string $name): void {
    $ids = $this->seed();
    $this->drupalLogin($this->drupalCreateUser([
      'access administration pages',
      'view the administration theme',
      'view payment page integrity',
      'authorize payment page scripts',
      'respond to payment page integrity alerts',
      'administer payment page integrity',
    ]));
    $screens = [
      'overview' => Url::fromRoute('commerce_payment_page_integrity.overview'),
      'scripts' => Url::fromRoute('commerce_payment_page_integrity.scripts'),
      'scripts-empty' => Url::fromRoute('commerce_payment_page_integrity.scripts', [], [
        'query' => ['type' => 'inline', 'status' => 'rejected'],
      ]),
      'script-pending' => Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $ids['pending']]),
      'script-changed' => Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $ids['changed']]),
      'script-inline' => Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $ids['inline']]),
      'script-add' => Url::fromRoute('commerce_payment_page_integrity.script_add'),
      'pages' => Url::fromRoute('commerce_payment_page_integrity.pages'),
      'page' => Url::fromRoute('commerce_payment_page_integrity.page', ['page_id' => 'checkout.default.review']),
      'alerts' => Url::fromRoute('commerce_payment_page_integrity.alerts'),
      'alert' => Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => $ids['alert']]),
      'violations' => Url::fromRoute('commerce_payment_page_integrity.violations'),
      'history' => Url::fromRoute('commerce_payment_page_integrity.history'),
      'export' => Url::fromRoute('commerce_payment_page_integrity.export'),
      'settings' => Url::fromRoute('commerce_payment_page_integrity.settings'),
      'run-check' => Url::fromRoute('commerce_payment_page_integrity.run_check'),
    ];
    $directory = getenv('CPPI_SCREENSHOTS') ?: '';
    foreach (['desktop' => [1280, 900], 'phone' => [375, 812]] as $size => [$width, $height]) {
      $this->getSession()->resizeWindow($width, $height);
      foreach ($screens as $screen => $url) {
        $this->drupalGet($url);
        $this->assertSession()->pageTextNotContains('The website encountered an unexpected error');
        $this->assertSession()->elementExists('css', 'h1');
        if ($size === 'phone') {
          $overflow = (int) $this->getSession()->evaluateScript('document.documentElement.scrollWidth - document.documentElement.clientWidth');
          $this->assertLessThanOrEqual(0, $overflow, $screen . ' does not scroll sideways on a phone.');
        }
        if ($directory !== '') {
          $this->getSession()->executeScript('document.querySelectorAll("details").forEach((d) => { d.open = true; });');
          $full = (int) $this->getSession()->evaluateScript('document.documentElement.scrollHeight');
          $this->getSession()->resizeWindow($width, min(max($full, $height), 6000));
          $this->createScreenshot($directory . '/' . $name . '-' . $size . '-' . $screen . '.png');
          $this->getSession()->resizeWindow($width, $height);
        }
      }
    }

    // On a phone the script table continues past the end of the line: the
    // cue shows until the table is scrolled to its end, in either direction
    // of writing, and comes back on the way back.
    $this->getSession()->resizeWindow(375, 812);
    $this->drupalGet($screens['scripts']);
    $region = '[aria-label="Scripts seen on payment pages"]';
    if ($name === 'default_admin') {
      // Default Admin wraps every table in its own scrolling box with its own
      // shadows, so the table scrolls in there and this region never needs
      // its cue: there must not be two.
      $this->assertLessThanOrEqual(1, (int) $this->getSession()->evaluateScript('(() => { const r = document.querySelector(\'' . $region . '\'); return r.scrollWidth - r.clientWidth; })()'));
      $this->assertSession()->elementNotExists('css', '.cppi-scroll-shell--more');
      $this->assertSession()->elementExists('css', $region . ' .table-scroll-wrapper table');
      return;
    }
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.cppi-scroll-shell--more > ' . $region));
    $this->assertSession()->elementExists('css', '.cppi-scroll-shell--more > .cppi-scroll-cue[aria-hidden="true"]');
    $this->getSession()->executeScript('const r = document.querySelector(\'' . $region . '\'); r.scrollLeft = (getComputedStyle(r).direction === "rtl" ? -1 : 1) * r.scrollWidth;');
    $this->assertTrue($this->getSession()->wait(10000, 'document.querySelector(".cppi-scroll-shell--more") === null'), 'The cue goes once the table is scrolled to its end.');
    $this->getSession()->executeScript('document.querySelector(\'' . $region . '\').scrollLeft = 0;');
    $this->assertNotNull($this->assertSession()->waitForElement('css', '.cppi-scroll-shell--more > ' . $region));
    // On a desktop the cue follows the table: shown only if it still does not
    // fit, which depends on the admin theme's spacing.
    $this->getSession()->resizeWindow(1280, 900);
    $this->assertTrue($this->getSession()->wait(10000, 'document.documentElement.clientWidth > 1000'));
    $this->assertTrue($this->getSession()->wait(10000, '(() => { const r = document.querySelector(\'' . $region . '\'); return (r.scrollWidth - r.clientWidth - Math.abs(r.scrollLeft) > 2) === r.parentElement.classList.contains("cppi-scroll-shell--more"); })()'), 'The cue shows exactly when the table does not fit.');
  }

}
