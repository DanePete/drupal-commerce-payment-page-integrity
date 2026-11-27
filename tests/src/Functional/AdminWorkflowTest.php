<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the admin screens and forms end to end.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class AdminWorkflowTest extends BrowserTestBase {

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
  protected $defaultTheme = 'stark';

  /**
   * The administrator.
   */
  protected UserInterface $admin;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalPlaceBlock('local_tasks_block');
    $this->drupalPlaceBlock('local_actions_block');
    $admin = $this->drupalCreateUser([
      'view payment page integrity',
      'authorize payment page scripts',
      'respond to payment page integrity alerts',
      'administer payment page integrity',
    ], 'jane.admin');
    $this->admin = $admin;
    $this->drupalLogin($admin);
  }

  /**
   * The settings form validates and saves, and records mode changes.
   */
  public function testSettingsForm(): void {
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.settings'));
    $this->assertSession()->fieldValueEquals('provider_checkout[checkout_steps]', "order_information\nreview\npayment");

    $this->submitForm([
      'interval' => '1209600',
      'risk_analysis_reference' => '',
      'base_url' => 'ftp://shop.example.test',
      'routes' => "no.such.route\nNot A Route",
      'additional_directives' => "script-src *\nframe-src https://js.example.test; img-src *\nconnect-src",
      'emails' => "security@example.test\nnot-an-email",
      'headers' => "x-frame-options\nbad header!",
      'excluded' => 'Checkout Review',
      'provider_checkout[checkout_steps]' => 'Review Step',
    ], 'Save configuration');
    foreach ([
      'An interval longer than a week needs a targeted risk analysis',
      'Enter an absolute http or https URL',
      'These are not valid route names: Not A Route.',
      'script-src cannot be added here.',
      'is not a valid source for frame-src.',
      'connect-src needs at least one source.',
      'These are not valid email addresses: not-an-email.',
      'These are not valid header names: bad header!.',
      'These are not valid page IDs: Checkout Review.',
      'These are not valid machine names: Review Step.',
    ] as $error) {
      $this->assertSession()->pageTextContains($error);
    }
    $this->assertSame('inventory', $this->config('commerce_payment_page_integrity.settings')->get('mode'), 'Nothing was saved.');
    $this->submitForm(['routes' => "no.such.route\ncommerce_cart.page", 'risk_analysis_reference' => 'TRA'], 'Save configuration');
    $this->assertSession()->pageTextContains('These routes do not exist: no.such.route.');

    $this->submitForm([
      'mode' => 'report_only',
      'interval' => '1209600',
      'risk_analysis_reference' => 'TRA-2026-04 in the security wiki',
      'base_url' => 'https://shop.example.test',
      'routes' => "entity.commerce_payment_method.add_form\ncommerce_cart.page",
      'additional_directives' => "frame-src https://js.example.test https://*.example.test\nconnect-src 'self' https://api.example.test",
      'emails' => "security@example.test\noncall@example.test",
      'headers' => "Content-Security-Policy\nx-frame-options",
      'excluded' => '',
      'provider_checkout[checkout_steps]' => "review\npayment",
      'provider_checkout[detect_payment_panes]' => FALSE,
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $config = $this->config('commerce_payment_page_integrity.settings');
    $this->assertSame('report_only', $config->get('mode'));
    $this->assertSame(1209600, $config->get('monitor.interval'));
    $this->assertSame(['entity.commerce_payment_method.add_form', 'commerce_cart.page'], $config->get('pages.routes'));
    $this->assertSame([
      ['directive' => 'frame-src', 'sources' => ['https://js.example.test', 'https://*.example.test']],
      ['directive' => 'connect-src', 'sources' => ["'self'", 'https://api.example.test']],
    ], $config->get('policy.additional_directives'));
    $this->assertSame(['content-security-policy', 'x-frame-options'], $config->get('monitor.headers'));
    $this->assertSame(['review', 'payment'], $config->get('commerce.checkout_steps'));
    $this->assertFalse($config->get('commerce.detect_payment_panes'));
    // The change is in the history with who made it, and the longer interval
    // weakened monitoring, which raises a critical alert.
    $events = $this->container->get(EventLog::class)->load(['type' => 'settings_changed'], 5);
    $this->assertNotEmpty($events);
    $changed = [];
    foreach ($events as $event) {
      $this->assertSame((int) $this->admin->id(), (int) $event['uid']);
      $changed += $event['data']['changes'];
    }
    $this->assertSame(['before' => 'inventory', 'after' => $config->get('mode')], $changed['mode']);
    $this->assertNotEmpty($this->container->get(AlertManager::class)->list(['type' => 'settings_weakened'], NULL));

    // The pages list follows the settings.
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.pages'));
    $this->assertSession()->pageTextContains('Default checkout: Review');
    $this->assertSession()->pageTextNotContains('Default checkout: Order information');
    $this->assertSession()->pageTextContains('Route commerce_cart.page');
    $this->assertSession()->pageTextContains('No: This step processes the payment');
  }

  /**
   * Scripts are reviewed, alerts answered, baselines accepted, evidence out.
   */
  public function testReviewWorkflow(): void {
    $page = new SensitivePage('checkout.default.review', 'Default checkout: Review', 'commerce_checkout.form', ['step' => 'review'], ['commerce_order']);
    $inventory = $this->container->get(ScriptInventory::class);
    $inventory->recordObservation($page, [
      new ObservedScript(ScriptType::File, 'core/misc/drupal.js', 'sha384-' . str_repeat('A', 64)),
      new ObservedScript(ScriptType::External, 'https://ads.example.test/tag.js'),
      new ObservedScript(ScriptType::Inline, 'sha384-' . str_repeat('C', 64), 'sha384-' . str_repeat('C', 64), 'window.dataLayer = [];'),
    ], 'live');
    $file = $inventory->loadByKey(ObservedScript::keyFor(ScriptType::File, 'core/misc/drupal.js'));
    $tag = $inventory->loadByKey(ObservedScript::keyFor(ScriptType::External, 'https://ads.example.test/tag.js'));
    $this->assertNotNull($file);
    $this->assertNotNull($tag);

    // Overview leads with what needs a response, then suggests the review.
    $critical = $this->container->get(AlertManager::class)->raise('check_failed', 'scheduled_check', AlertSeverity::Critical, 'The check could not run.', [], NULL);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.overview'));
    $this->assertSession()->elementTextContains('css', '[data-drupal-messages], .messages', 'There is 1 unresolved critical alert.');
    $this->assertSession()->pageTextContains('Unresolved alerts 1 critical,');
    $this->assertSession()->linkExists('Respond to the critical alert.');
    $this->container->get(AlertManager::class)->respond($critical, 'resolved', 'Cron was down; it runs again.', $this->admin);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.overview'));
    $this->assertSession()->pageTextNotContains('unresolved critical alert');
    $this->assertSession()->pageTextContains('0 authorized, 3 awaiting review');
    // The payment step and, with no gateway that saves cards, the form for
    // adding one are never requested, so they have no baseline to review.
    $this->assertSession()->pageTextContains('4 pages, 2 without a reviewed header baseline');
    $this->assertSession()->linkExists('Review 3 scripts awaiting authorization.');
    $this->clickLink('Review 3 scripts awaiting authorization.');
    $this->assertSession()->fieldValueEquals('status', 'pending');
    $this->assertSession()->pageTextContains('core/misc/drupal.js');
    // An inline script shows the start of its content, escaped, and the
    // table can be scrolled from the keyboard on a narrow screen.
    $this->assertSession()->elementTextContains('css', 'code.cppi-excerpt-line', 'window.dataLayer = [];');
    $this->assertSession()->elementExists('css', 'div.cppi-scroll[role="region"][tabindex="0"][aria-label="Scripts seen on payment pages"] > table');

    // Filters.
    $this->submitForm(['type' => 'external'], 'Filter');
    $this->assertSession()->pageTextContains('https://ads.example.test/tag.js');
    $this->assertSession()->pageTextNotContains('core/misc/drupal.js');

    // Authorize the file; a justification is required.
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $file->id]));
    $this->assertSession()->pageTextContains('drupal.js');
    $this->submitForm(['justification' => 'ok'], 'Authorize');
    $this->assertSession()->pageTextContains('Write a justification of at least 10 characters.');
    $this->submitForm(['justification' => 'Drupal core JavaScript, needed by every behavior on the page.'], 'Authorize');
    $this->assertSession()->pageTextContains('The script is authorized.');
    $this->assertSession()->pageTextContains('jane.admin');
    $this->assertSame(ScriptStatus::Authorized, $inventory->load($file->id)?->status);

    // Reject the advertising tag; pinning needs a valid integrity value.
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $tag->id]));
    $this->submitForm([
      'justification' => 'Advertising, not needed on payment pages.',
      'pin' => TRUE,
      'sri_hash' => 'sha1-nope',
    ], 'Authorize');
    $this->assertSession()->pageTextContains('Enter an integrity value such as sha384');
    $this->submitForm(['justification' => 'Advertising, not needed on payment pages.'], 'Reject');
    $this->assertSession()->pageTextContains('The script is rejected.');
    $this->assertSame(ScriptStatus::Rejected, $inventory->load($tag->id)?->status);

    // The inline excerpt is shown escaped.
    $inline = $inventory->list(['type' => 'inline'], NULL)[0];
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $inline->id]));
    $this->assertSession()->elementTextContains('css', 'pre.cppi-excerpt', 'window.dataLayer = [];');

    // Add a source by hand.
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.script_add'));
    $this->submitForm(['url' => 'http://m.example.test/', 'justification' => 'Fraud detection frame of the provider.'], 'Add and authorize');
    $this->assertSession()->pageTextContains('Enter an absolute https URL');
    $this->submitForm(['url' => 'https://M.Example.test/', 'justification' => 'Fraud detection frame of the provider.'], 'Add and authorize');
    $this->assertSession()->pageTextContains('The source is in the inventory and authorized.');
    $this->assertNotNull($inventory->loadByKey(ObservedScript::keyFor(ScriptType::External, 'https://m.example.test/')));

    // Answer an alert whose summary is hostile.
    $alert_id = $this->container->get(AlertManager::class)->raise('violation', 'x', AlertSeverity::Warning, '<img src=x onerror=alert(1)> blocked', [], $page->id, NULL);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.alerts'));
    $this->assertSession()->responseNotContains('<img src=x onerror');
    $this->assertSession()->responseContains('&lt;img src=x onerror=alert(1)&gt; blocked');
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => $alert_id]));
    $this->submitForm(['note' => 'A browser extension injected it.'], 'Resolve');
    $this->assertSession()->pageTextContains('The alert is resolved.');
    $this->assertSame('resolved', $this->container->get(AlertManager::class)->load($alert_id)['status'] ?? NULL);

    // Reports over the allowance are one counted row, said in words.
    \Drupal::database()->insert('cppi_violation')->fields([
      'report_key' => 'flood:made-up',
      'page_id' => $page->id,
      'directive' => 'flood',
      'blocked' => 'Reports of new kinds over the hourly allowance, counted only',
      'source_file' => '',
      'line' => 0,
      'column_number' => 0,
      'disposition' => 'report',
      'sample' => '',
      'document_path' => '',
      'noise' => 0,
      'first_seen' => \Drupal::time()->getRequestTime(),
      'last_seen' => \Drupal::time()->getRequestTime(),
      'occurrences' => 31,
    ])->execute();
    \Drupal::service('cache_tags.invalidator')->invalidateTags(['commerce_payment_page_integrity:violations']);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.violations'));
    $this->assertSession()->elementTextContains('css', 'td[colspan="5"]', 'Reports of new kinds beyond the hourly allowance, counted but not stored');
    $this->assertSession()->pageTextNotContains('Reported (ran)');

    // Accept a header baseline.
    $pages = $this->container->get(PageRepository::class);
    $pages->saveCheck($page->id, $page->label, 'ok', 200, 'No changes.', ['x-frame-options' => ['DENY']], []);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.page', ['page_id' => $page->id]));
    $this->submitForm([], 'Accept as baseline');
    $this->assertSession()->pageTextContains('The headers last received are the baseline now.');
    // A clean result is said once.
    $this->assertSession()->pageTextContains('No changes');
    $this->assertSession()->pageTextNotContains('No changes: No changes.');
    $state = $pages->load($page->id);
    $this->assertNotNull($state);
    $this->assertSame((int) $this->admin->id(), $state['baseline_by']);
    $this->assertSame(['x-frame-options' => ['DENY']], $state['baseline_headers']);

    // History records it all.
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.history'));
    $this->assertSession()->pageTextContains('Drupal core JavaScript, needed by every behavior on the page.');
    $this->assertSession()->pageTextContains('The security header baseline of Default checkout: Review was accepted.');
    $this->assertSession()->pageTextContains('Header baseline accepted');
    $this->submitForm(['type' => 'rejected'], 'Filter');
    $this->assertSession()->pageTextContains('Advertising, not needed on payment pages.');
    $this->assertSession()->pageTextNotContains('Drupal core JavaScript, needed by every behavior on the page.');

    // Evidence downloads.
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.export_download', [
      'dataset' => 'inventory',
      'format' => 'csv',
    ]));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseHeaderContains('Content-Type', 'text/csv');
    $this->assertSession()->responseHeaderContains('Content-Disposition', 'attachment; filename="payment-page-integrity-inventory-');
    $this->assertSession()->responseHeaderContains('Cache-Control', 'no-store');
    $csv = $this->getSession()->getPage()->getContent();
    $lines = array_filter(explode("\n", $csv));
    $this->assertStringStartsWith('id,type,identifier,status,justification,decided_by_uid,decided_by,decided_at', $lines[0]);
    $this->assertStringContainsString('jane.admin', $csv);

    $this->container->get(AlertManager::class)->raise('violation', 'formula', AlertSeverity::Notice, '=HYPERLINK("https://evil.example.test","open")', [], $page->id, NULL);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.export_download', [
      'dataset' => 'alerts',
      'format' => 'csv',
    ]));
    $this->assertStringContainsString("\"'=HYPERLINK(\"\"https://evil.example.test\"\",\"\"open\"\")\"", $this->getSession()->getPage()->getContent(), 'A formula from untrusted input is neutralized.');

    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.export_download', [
      'dataset' => 'all',
      'format' => 'json',
    ]));
    $data = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertIsArray($data);
    $this->assertSame(['context', 'inventory', 'history', 'alerts', 'violations', 'pages'], array_keys($data));
    $this->assertCount(4, $data['inventory']);
    $this->assertSame('inventory', $data['context']['policy_mode']);
    $exports = $this->container->get(EventLog::class)->load(['type' => 'evidence_exported'], 10);
    $this->assertCount(3, $exports, 'Every download is recorded.');
  }

  /**
   * Local files are decided together; other scripts one at a time.
   */
  public function testBulkDecisions(): void {
    $page = new SensitivePage('checkout.default.review', 'Default checkout: Review', 'commerce_checkout.form', ['step' => 'review'], ['commerce_order']);
    $inventory = $this->container->get(ScriptInventory::class);
    $files = ['core/misc/a.js' => 'A', 'core/misc/b.js' => 'B', 'core/misc/c.js' => 'C'];
    $observed = [];
    foreach ($files as $path => $letter) {
      $observed[] = new ObservedScript(ScriptType::File, $path, 'sha384-' . str_repeat($letter, 64));
    }
    $observed[] = new ObservedScript(ScriptType::External, 'https://pay.example.test/sdk.js');
    $observed[] = new ObservedScript(ScriptType::Inline, 'sha384-' . str_repeat('D', 64), 'sha384-' . str_repeat('D', 64), 'window.acme = 1;');
    $inventory->recordObservation($page, $observed, 'live');
    $id = static function (ScriptType $type, string $identifier) use ($inventory): int {
      $record = $inventory->loadByKey(ObservedScript::keyFor($type, $identifier));
      return (int) $record?->id;
    };
    [$a, $b, $c] = array_map(static fn (string $path): int => $id(ScriptType::File, $path), array_keys($files));
    $external = $id(ScriptType::External, 'https://pay.example.test/sdk.js');
    $inline = $id(ScriptType::Inline, 'sha384-' . str_repeat('D', 64));
    $list = Url::fromRoute('commerce_payment_page_integrity.scripts');

    // Someone who may only read the inventory gets the plain list.
    $this->drupalLogin($this->drupalCreateUser(['view payment page integrity']));
    $this->drupalGet($list);
    $this->assertSession()->pageTextContains('core/misc/a.js');
    $this->assertSession()->buttonNotExists('Authorize selected');
    $this->assertSession()->fieldNotExists("table[$a]");

    // A reviewer can select local files only.
    $this->drupalLogin($this->admin);
    $this->drupalGet($list);
    $this->assertSession()->fieldEnabled("table[$a]");
    $this->assertSession()->fieldDisabled("table[$external]");
    $this->assertSession()->fieldDisabled("table[$inline]");
    $this->submitForm([], 'Authorize selected');
    $this->assertSession()->pageTextContains('Select at least one local file.');
    $this->assertSession()->pageTextContains('Write a justification of at least 10 characters.');

    $why = 'Drupal core files served from our own server; integrity by content hash.';
    $this->submitForm(["table[$a]" => TRUE, "table[$b]" => TRUE, 'justification' => $why], 'Authorize selected');
    $this->assertSession()->pageTextContains('2 local files are authorized.');
    foreach ([$a, $b] as $script_id) {
      $record = $inventory->load($script_id);
      $this->assertSame(ScriptStatus::Authorized, $record?->status);
      $this->assertSame($why, $record->justification);
      $this->assertSame($record->currentHash, $record->authorizedHash, 'The authorization covers the content listed.');
    }
    $events = $this->container->get(EventLog::class)->load(['script_id' => $a, 'type' => 'authorized'], 5);
    $this->assertSame('list', $events[0]['data']['via'] ?? NULL);
    $this->assertSame(ScriptStatus::Pending, $inventory->load($external)?->status);
    $this->assertSame(ScriptStatus::Pending, $inventory->load($inline)?->status);

    // A file that changes after the list was shown is not authorized.
    $this->drupalGet($list);
    $inventory->recordObservation($page, [new ObservedScript(ScriptType::File, 'core/misc/c.js', 'sha384-' . str_repeat('E', 64))], 'live');
    $this->submitForm(["table[$a]" => TRUE, "table[$c]" => TRUE, 'justification' => $why], 'Authorize selected');
    $this->assertSession()->pageTextContains('One file changed after this list was shown, so it was not authorized. Review it again.');
    $this->assertSession()->pageTextContains('One selected file was already authorized and is unchanged.');
    $this->assertSame(ScriptStatus::Pending, $inventory->load($c)?->status);

    // The new version, shown now, can be authorized; or rejected.
    $this->submitForm(["table[$c]" => TRUE, 'justification' => 'Not needed on payment pages.'], 'Reject selected');
    $this->assertSession()->pageTextContains('One local file is rejected.');
    // A separate call: PHPStan would carry the earlier load's narrowing over.
    $rejected = $this->container->get(ScriptInventory::class)->load($c);
    $this->assertSame(ScriptStatus::Rejected, $rejected?->status);
  }

}
