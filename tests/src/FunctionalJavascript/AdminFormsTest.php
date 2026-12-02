<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\FunctionalJavascript;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Core\Url;
use Drupal\FunctionalJavascriptTests\WebDriverTestBase;
use Drupal\Tests\commerce_payment_page_integrity\Traits\CheckoutSetupTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drives every administration form the way a person does.
 *
 * Each step types and then presses the button at once, with no wait for the
 * browser's scripts in between: that is the speed at which a form that
 * rebuilds itself over AJAX drops the last value typed. The module's forms
 * must keep what was typed whatever runs while the button is pressed, so
 * every rule, option and error path is walked here, not one happy path.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class AdminFormsTest extends WebDriverTestBase {

  use CheckoutSetupTrait;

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
   * The administrator.
   */
  protected UserInterface $admin;

  /**
   * A made-up payment page the scripts were seen on.
   */
  protected SensitivePage $paymentPage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->admin = $this->drupalCreateUser([
      'view payment page integrity',
      'authorize payment page scripts',
      'respond to payment page integrity alerts',
      'administer payment page integrity',
    ], 'jane.admin');
    $this->drupalLogin($this->admin);
    $this->paymentPage = new SensitivePage('checkout.default.review', 'Default checkout: Review', 'commerce_checkout.form', ['step' => 'review'], ['commerce_order']);
  }

  /**
   * Types into a field and presses a button straight away.
   *
   * @param array<string, string> $values
   *   Field names and what to type.
   * @param string $button
   *   The button.
   */
  protected function typeAndPress(array $values, string $button): void {
    $page = $this->getSession()->getPage();
    foreach ($values as $field => $value) {
      $page->fillField($field, $value);
    }
    // What the browser holds is what it posts, so a value lost here is the
    // browser's doing, not the form's.
    foreach ($values as $field => $value) {
      $held = $page->findField($field)?->getValue();
      $this->assertIsString($held, "The browser has a field named $field.");
      $this->assertSame(str_replace("\r\n", "\n", $value), str_replace("\r\n", "\n", $held), "The browser holds what was typed into $field.");
    }
    $page->pressButton($button);
  }

  /**
   * Opens a collapsed section of a form, as a person does before typing.
   *
   * @param string $title
   *   Part of the section's title.
   */
  protected function openDetails(string $title): void {
    $closed = $this->getSession()->getPage()->find('xpath', '//details[not(@open)]/summary[contains(normalize-space(.), "' . $title . '")]');
    $closed?->click();
  }

  /**
   * Waits for a message, failing the test when it never comes.
   *
   * @param string $text
   *   The text.
   */
  protected function expectText(string $text): void {
    $this->assertTrue($this->assertSession()->waitForText($text, 20000), 'The page says: ' . $text);
  }

  /**
   * Waits for the page a filter form leads to.
   *
   * The list is on the page before the filter is applied as well, so its
   * presence says nothing; the address changes only once the filtered page
   * has replaced it.
   *
   * @param string $query
   *   A name=value pair the filtered page's address carries.
   */
  protected function expectFilteredPage(string $query): void {
    $condition = 'window.location.search.indexOf(' . json_encode($query) . ') !== -1 && document.readyState === "complete"';
    $this->assertTrue($this->getSession()->wait(20000, $condition), 'The filtered page has ' . $query . ' in its address.');
  }

  /**
   * Reads the saved settings afresh.
   *
   * The site saved them in another process. Resetting the config factory
   * alone is not enough where APCu runs on the command line (as on
   * drupal.org's CI): the fast cache reads its last write time once per
   * process and goes on serving the copy from before the save.
   */
  protected function settings(): mixed {
    $this->refreshVariables();
    return $this->container->get('config.factory')->get('commerce_payment_page_integrity.settings');
  }

  /**
   * Records what a customer's page view found.
   *
   * @param list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript> $scripts
   *   The scripts.
   */
  protected function observe(array $scripts): void {
    $this->container->get(ScriptInventory::class)->recordObservation($this->paymentPage, $scripts, 'live');
  }

  /**
   * Returns an inventory item by the script it stands for.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptType $type
   *   The type.
   * @param string $identifier
   *   The identifier.
   */
  protected function record(ScriptType $type, string $identifier): ScriptRecord {
    $record = $this->container->get(ScriptInventory::class)->loadByKey(ObservedScript::keyFor($type, $identifier));
    $this->assertNotNull($record, 'The inventory holds ' . $identifier);
    return $record;
  }

  /**
   * Returns the address of a script's review page.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptType $type
   *   The type.
   * @param string $identifier
   *   The identifier.
   */
  protected function scriptUrl(ScriptType $type, string $identifier): Url {
    return Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $this->record($type, $identifier)->id]);
  }

  /**
   * The settings form: errors, every mode, every option, typed at speed.
   */
  public function testSettingsForm(): void {
    $page = $this->getSession()->getPage();
    $form = Url::fromRoute('commerce_payment_page_integrity.settings');
    $this->drupalGet($form);

    // Error path: wrong values typed into several sections, then Save at once.
    $this->openDetails('Other payment pages');
    $this->typeAndPress([
      'base_url' => 'ftp://shop.example.test',
      'routes' => "no.such.route\ncommerce_cart.page",
      'emails' => "security@example.test\nnot-an-email",
    ], 'Save configuration');
    $this->expectText('Enter an absolute http or https URL');
    $this->expectText('These routes do not exist: no.such.route.');
    $this->expectText('These are not valid email addresses: not-an-email.');
    $this->assertSame('inventory', $this->settings()->get('mode'), 'Nothing was saved.');

    // Fix them and save at once.
    $this->openDetails('Other payment pages');
    $this->typeAndPress([
      'base_url' => 'https://shop.example.test',
      'routes' => "entity.commerce_payment_method.add_form\ncommerce_cart.page",
      'emails' => "security@example.test\noncall@example.test",
    ], 'Save configuration');
    $this->expectText('The configuration options have been saved.');
    // The site's own record of the save, read straight from the database,
    // tells a value the form dropped from one this process reads stale.
    $saved = $this->container->get(EventLog::class)->load(['type' => 'settings_changed'], 1)[0]['data']['changes'] ?? [];
    $this->assertSame('https://shop.example.test', $this->settings()->get('monitor.base_url'), 'The site recorded: ' . json_encode($saved['monitor.base_url'] ?? 'no change to monitor.base_url'));
    $this->assertSame(['entity.commerce_payment_method.add_form', 'commerce_cart.page'], $this->settings()->get('pages.routes'));
    $this->assertSame(['security@example.test', 'oncall@example.test'], $this->settings()->get('alerts.emails'));

    // Every mode, one after the other, each saved the moment it is chosen.
    foreach (['report_only', 'enforce', 'inventory'] as $mode) {
      $page->selectFieldOption('mode', $mode);
      $page->pressButton('Save configuration');
      $this->expectText('The configuration options have been saved.');
      $this->assertSame($mode, $this->settings()->get('mode'), 'Mode ' . $mode . ' was saved.');
    }

    // Additional directives: a rule that is refused, then rules that are not.
    $this->openDetails('Policy');
    $this->typeAndPress(['additional_directives' => "script-src *\nframe-src https://js.example.test; img-src *"], 'Save configuration');
    $this->expectText('script-src cannot be added here.');
    $this->expectText('is not a valid source for frame-src.');
    $this->openDetails('Policy');
    $this->typeAndPress(['additional_directives' => "frame-src https://js.example.test https://*.example.test\nconnect-src 'self' https://api.example.test"], 'Save configuration');
    $this->expectText('The configuration options have been saved.');
    $this->assertSame([
      ['directive' => 'frame-src', 'sources' => ['https://js.example.test', 'https://*.example.test']],
      ['directive' => 'connect-src', 'sources' => ["'self'", 'https://api.example.test']],
    ], $this->settings()->get('policy.additional_directives'));

    // Weakening the policy: clear a box and Save before anything redraws.
    $this->openDetails('Policy');
    $page->uncheckField('strict_dynamic');
    $page->pressButton('Save configuration');
    $this->expectText('The configuration options have been saved.');
    $this->assertFalse($this->settings()->get('policy.strict_dynamic'));
    $alerts = $this->container->get(AlertManager::class);
    $this->assertNotEmpty($alerts->list(['type' => 'settings_weakened'], NULL), 'Turning strict-dynamic off raised a critical alert.');
    $this->openDetails('Policy');
    $page->checkField('strict_dynamic');
    $page->checkField('allow_unsafe_eval');
    $page->selectFieldOption('changed_script_action', 'allow');
    $page->uncheckField('local_sri');
    $page->pressButton('Save configuration');
    $this->expectText('The configuration options have been saved.');
    $this->assertTrue($this->settings()->get('policy.strict_dynamic'));
    $this->assertTrue($this->settings()->get('policy.allow_unsafe_eval'));
    $this->assertSame('allow', $this->settings()->get('policy.changed_script_action'));
    $this->assertFalse($this->settings()->get('policy.local_sri'));

    // A longer interval needs its risk analysis: refused, then typed and saved.
    $this->openDetails('Change and tamper detection');
    $page->selectFieldOption('interval', '1209600');
    $page->pressButton('Save configuration');
    $this->expectText('An interval longer than a week needs a targeted risk analysis');
    $this->typeAndPress(['risk_analysis_reference' => 'TRA-2026-04 in the security wiki'], 'Save configuration');
    $this->expectText('The configuration options have been saved.');
    $this->assertSame(1209600, $this->settings()->get('monitor.interval'));
    $this->assertSame('TRA-2026-04 in the security wiki', $this->settings()->get('monitor.risk_analysis_reference'));

    // Numbers, a list of hosts and the headers to watch.
    $this->openDetails('Violation reports');
    $this->openDetails('Inventory');
    $this->typeAndPress([
      'sample_percent' => '50',
      'client_limit' => '30',
      'max_pending_inline' => '5',
      'file_hosts' => 'https://files.example.test/',
      'headers' => "Content-Security-Policy\nX-Frame-Options",
      'email_hourly_limit' => '12',
    ], 'Save configuration');
    $this->expectText('The configuration options have been saved.');
    $this->assertSame(50, $this->settings()->get('reporting.sample_percent'));
    $this->assertSame(30, $this->settings()->get('reporting.client_limit'));
    $this->assertSame(5, $this->settings()->get('inventory.max_pending_inline'));
    $this->assertSame(['https://files.example.test/'], $this->settings()->get('monitor.file_hosts'));
    $this->assertSame(['content-security-policy', 'x-frame-options'], $this->settings()->get('monitor.headers'));
    $this->assertSame(12, $this->settings()->get('alerts.email_hourly_limit'));

    // The checkout provider's own section.
    $this->openDetails('Checkout payment pages');
    $this->typeAndPress(['provider_checkout[checkout_steps]' => "review\npayment"], 'Save configuration');
    $this->expectText('The configuration options have been saved.');
    $this->assertSame(['review', 'payment'], $this->settings()->get('commerce.checkout_steps'));

    // The probe account, typed in full and saved before the suggestions show.
    $probe = $this->drupalCreateUser([], 'probe.person');
    $this->openDetails('Change and tamper detection');
    $this->typeAndPress(['probe_account' => 'probe.person'], 'Save configuration');
    $this->expectText('The configuration options have been saved.');
    $this->refreshVariables();
    $this->assertSame((int) $probe->id(), (int) $this->container->get(ProbeAccount::class)->load()?->id(), 'The account typed last is the one saved.');

    // Every change was recorded, with who made it.
    $events = $this->container->get(EventLog::class)->load(['type' => 'settings_changed'], 50);
    $this->assertGreaterThanOrEqual(8, count($events));
    foreach ($events as $event) {
      $this->assertSame((int) $this->admin->id(), (int) $event['uid']);
    }
  }

  /**
   * Authorizing, pinning, rejecting and revoking scripts.
   */
  public function testScriptDecisions(): void {
    $lib = 'https://js.example.test/lib@1.2.3/lib.min.js';
    $tag = 'https://tag.example.test/t.js?v=1700000001';
    $this->observe([
      new ObservedScript(ScriptType::File, 'core/misc/drupal.js', 'sha384-' . str_repeat('A', 64)),
      new ObservedScript(ScriptType::External, $lib, 'sha384-' . str_repeat('B', 64)),
      new ObservedScript(ScriptType::External, $tag),
      new ObservedScript(ScriptType::External, 'https://ads.example.test/ad.js'),
      new ObservedScript(ScriptType::Inline, 'sha384-' . str_repeat('C', 64), 'sha384-' . str_repeat('C', 64), 'window.dataLayer = [];'),
    ]);
    $page = $this->getSession()->getPage();
    $inventory = $this->container->get(ScriptInventory::class);

    // A justification that is too short, then a proper one, typed and sent.
    $this->drupalGet($this->scriptUrl(ScriptType::File, 'core/misc/drupal.js'));
    $this->typeAndPress(['justification' => 'ok'], 'Authorize');
    $this->expectText('Write a justification of at least 10 characters.');
    $this->typeAndPress(['justification' => 'Drupal core JavaScript, needed by every behavior on the page.'], 'Authorize');
    $this->expectText('The script is authorized.');
    $authorized = $this->record(ScriptType::File, 'core/misc/drupal.js');
    $this->assertSame(ScriptStatus::Authorized, $authorized->status);
    $this->assertSame((int) $this->admin->id(), $authorized->authorizedBy);

    // Revoke it again, with a reason, at the same speed.
    $this->typeAndPress(['justification' => 'The page no longer uses this file.'], 'Revoke authorization');
    $this->expectText('The authorization is revoked');
    $this->assertSame(ScriptStatus::Pending, $this->record(ScriptType::File, 'core/misc/drupal.js')->status);

    // A versioned external script, pinned with Subresource Integrity.
    $this->drupalGet($this->scriptUrl(ScriptType::External, $lib));
    $page->checkField('pin');
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '[name="sri_hash"]'), 'The integrity field appears when pinning is chosen.');
    $this->typeAndPress([
      'sri_hash' => 'sha1-nope',
      'justification' => 'Charting library, version fixed in the URL.',
    ], 'Authorize');
    $this->expectText('Enter an integrity value such as sha384');
    $page->checkField('pin');
    $this->assertNotNull($this->assertSession()->waitForElementVisible('css', '[name="sri_hash"]'));
    $page->selectFieldOption('monitoring', 'hash');
    $this->typeAndPress([
      'sri_hash' => 'sha384-' . str_repeat('B', 64),
      'justification' => 'Charting library, version fixed in the URL.',
    ], 'Authorize');
    $this->expectText('The script is authorized.');
    $pinned = $this->record(ScriptType::External, $lib);
    $this->assertSame(ScriptStatus::Authorized, $pinned->status);
    $this->assertSame('sha384-' . str_repeat('B', 64), $pinned->sriHash);
    $this->assertSame('hash', $pinned->monitoring);

    // An address with a per-view value in its query: allow any query string.
    $this->drupalGet($this->scriptUrl(ScriptType::External, $tag));
    $page->checkField('any_query');
    $this->typeAndPress(['justification' => 'Tag manager; the value in the query changes on every view.'], 'Authorize');
    $this->expectText('The address is authorized with any query string.');
    $this->assertSame(ScriptStatus::Authorized, $this->record(ScriptType::External, 'https://tag.example.test/t.js?*')->status);

    // An external script followed by source only, not by content.
    $this->observe([new ObservedScript(ScriptType::External, 'https://sdk.example.test/pay.js')]);
    $this->drupalGet($this->scriptUrl(ScriptType::External, 'https://sdk.example.test/pay.js'));
    $page->selectFieldOption('monitoring', 'origin');
    $this->typeAndPress(['justification' => 'Payment SDK the provider updates in place.'], 'Authorize');
    $this->expectText('The script is authorized.');
    $this->assertSame('origin', $this->record(ScriptType::External, 'https://sdk.example.test/pay.js')->monitoring);

    // An inline script, authorized by its hash.
    $inline = $inventory->list(['type' => 'inline'], NULL)[0];
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.script', ['script_id' => $inline->id]));
    $this->typeAndPress(['justification' => 'Sets up the data layer the payment form reads.'], 'Authorize');
    $this->expectText('The script is authorized.');

    // Rejecting is a decision with a reason too.
    $this->drupalGet($this->scriptUrl(ScriptType::External, 'https://ads.example.test/ad.js'));
    $this->typeAndPress(['justification' => 'Advertising, not needed on payment pages.'], 'Reject');
    $this->expectText('The script is rejected.');
    $this->assertSame(ScriptStatus::Rejected, $this->record(ScriptType::External, 'https://ads.example.test/ad.js')->status);

    // A file no library declares can never receive the nonce: the form says so.
    $this->observe([new ObservedScript(ScriptType::File, 'themes/custom/acme/js/loose.js', 'sha384-' . str_repeat('F', 64))]);
    $this->drupalGet($this->scriptUrl(ScriptType::File, 'themes/custom/acme/js/loose.js'));
    $this->assertSession()->pageTextContains('This file is not part of a Drupal library');
  }

  /**
   * A script that changes while the form is open is not authorized blind.
   */
  public function testContentChangedWhileReviewing(): void {
    $url = 'https://vendor.example.test/widget.js';
    $this->observe([new ObservedScript(ScriptType::External, $url, 'sha384-' . str_repeat('D', 64))]);
    $this->drupalGet($this->scriptUrl(ScriptType::External, $url));
    $this->assertSession()->pageTextContains('sha384-' . str_repeat('D', 64));

    // A check downloads a different version while the reviewer is typing.
    $this->observe([new ObservedScript(ScriptType::External, $url, 'sha384-' . str_repeat('E', 64))]);
    $this->typeAndPress(['justification' => 'Widget the provider hosts for the card form.'], 'Authorize');
    $this->expectText('changed while you were reviewing it, so nothing was authorized');
    $this->assertSame(ScriptStatus::Pending, $this->record(ScriptType::External, $url)->status);

    // The form now shows the new version, and deciding again works.
    $this->assertSession()->pageTextContains('sha384-' . str_repeat('E', 64));
    $this->typeAndPress(['justification' => 'Widget the provider hosts for the card form.'], 'Authorize');
    $this->expectText('The script is authorized.');
    $this->assertSame('sha384-' . str_repeat('E', 64), $this->record(ScriptType::External, $url)->authorizedHash);
  }

  /**
   * Adding a source, answering alerts, accepting baselines, filtering lists.
   */
  public function testSourcesAlertsBaselinesAndFilters(): void {
    $page = $this->getSession()->getPage();

    // Add a source by hand: each refusal, then a good one.
    $add = Url::fromRoute('commerce_payment_page_integrity.script_add');
    $this->drupalGet($add);
    $this->typeAndPress(['url' => 'http://m.example.test/', 'justification' => 'Fraud detection frame of the provider.'], 'Add and authorize');
    $this->expectText('Enter an absolute https URL');
    $reason = 'Fraud detection frame of the provider.';
    $this->typeAndPress(['url' => 'https://cdn.jsdelivr.net/', 'justification' => $reason], 'Add and authorize');
    $this->expectText('Anyone can publish scripts on cdn.jsdelivr.net');
    $this->typeAndPress(['url' => 'https://m.example.test/', 'justification' => 'short'], 'Add and authorize');
    $this->expectText('Write a justification of at least 10 characters.');
    $this->typeAndPress(['url' => 'https://M.Example.test/', 'justification' => $reason], 'Add and authorize');
    $this->expectText('The source is in the inventory and authorized.');
    $this->assertSame(ScriptStatus::Authorized, $this->record(ScriptType::External, 'https://m.example.test/')->status);

    // An alert: acknowledge it, then resolve it, with notes typed at speed.
    $alerts = $this->container->get(AlertManager::class);
    $id = $alerts->raise('violation', 'forms-1', AlertSeverity::Warning, 'Unauthorized script https://x.example.test/a.js was blocked on Review.', [], 'checkout.default.review');
    $alert = Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => $id]);
    $this->drupalGet($alert);
    // Post the empty note whatever the browser would do with a required
    // field, and wait for the form's own refusal: some themes let the browser
    // stop the submission and some do not, and the page must be back before
    // the next step types into it.
    $this->getSession()->executeScript('document.querySelector(\'[name="note"]\').form.noValidate = true;');
    $page->pressButton('Resolve');
    $this->expectText('What you found or did field is required.');
    $this->assertSame('open', $alerts->load($id)['status'] ?? NULL, 'An empty note answers nothing.');
    $this->typeAndPress(['note' => 'Looking into it with the provider.'], 'Acknowledge');
    $this->expectText('The alert is acknowledged.');
    $this->assertSame('acknowledged', $alerts->load($id)['status'] ?? NULL);
    $this->typeAndPress(['note' => 'A browser extension injected it; nothing on the server changed.'], 'Resolve');
    $this->expectText('The alert is resolved.');
    $this->assertSame('resolved', $alerts->load($id)['status'] ?? NULL);

    // A condition that cleared stays open until a person answers it.
    $cleared = $alerts->raise('policy_missing', 'checkout.default.review', AlertSeverity::Critical, 'The payment page policy is missing.', [], 'checkout.default.review');
    $alerts->resolveOpen('policy_missing', 'checkout.default.review', 'The policy was present on a later check.');
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => $cleared]));
    $this->expectText('The alert stays open');
    $this->typeAndPress(['note' => 'Our edge rule dropped the header for an hour; fixed.'], 'Resolve');
    $this->expectText('The alert is resolved.');

    // A header baseline: accept what was read, and refuse what changed since.
    $pages = $this->container->get(PageRepository::class);
    $pages->saveCheck('checkout.default.review', 'Default checkout: Review', 'ok', 200, 'No changes.', ['x-frame-options' => ['DENY']], []);
    $review = Url::fromRoute('commerce_payment_page_integrity.page', ['page_id' => 'checkout.default.review']);
    $this->drupalGet($review);
    $this->openDetails('Accept the last received headers');
    $pages->saveCheck('checkout.default.review', 'Default checkout: Review', 'ok', 200, 'No changes.', ['x-frame-options' => ['SAMEORIGIN']], []);
    $page->pressButton('Accept as baseline');
    $this->expectText('A check received different headers while you were reviewing them');
    $this->assertNotSame((int) $this->admin->id(), (int) ($pages->load('checkout.default.review')['baseline_by'] ?? 0), 'Nothing was accepted.');
    $this->openDetails('Accept the last received headers');
    $page->pressButton('Accept as baseline');
    $this->expectText('The headers last received are the baseline now.');
    $this->assertSame((int) $this->admin->id(), (int) ($pages->load('checkout.default.review')['baseline_by'] ?? 0));
    $this->assertSame(['x-frame-options' => ['SAMEORIGIN']], $pages->load('checkout.default.review')['baseline_headers'] ?? NULL);

    // Filters: choose and press Filter at once, on every list that has one.
    $this->observe([
      new ObservedScript(ScriptType::File, 'core/misc/drupal.js', 'sha384-' . str_repeat('A', 64)),
      new ObservedScript(ScriptType::External, 'https://js.example.test/v3/', 'sha384-' . str_repeat('B', 64)),
    ]);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.scripts'));
    $page->selectFieldOption('type', 'external');
    $page->pressButton('Filter');
    $this->expectFilteredPage('type=external');
    $this->expectText('https://js.example.test/v3/');
    $this->assertSession()->pageTextNotContains('core/misc/drupal.js');
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.history'));
    $page->selectFieldOption('type', 'authorized');
    $page->pressButton('Filter');
    $this->expectFilteredPage('type=authorized');
    $this->assertTrue($this->assertSession()->waitForElementVisible('css', 'table.cppi-table') !== NULL);
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.alerts'));
    $page->selectFieldOption('status', 'resolved');
    $page->pressButton('Filter');
    $this->expectFilteredPage('status=resolved');
    $this->assertTrue($this->assertSession()->waitForElementVisible('css', 'table.cppi-table') !== NULL);
  }

  /**
   * Running the check from the administration pages, through the batch.
   */
  public function testRunCheck(): void {
    $this->setUpShop();
    $this->config('commerce_payment_page_integrity.settings')->set('monitor.base_url', $this->baseUrl)->save();
    $this->drupalGet(Url::fromRoute('commerce_payment_page_integrity.run_check'));
    $this->assertSession()->buttonExists('Run the check');
    $this->assertSession()->pageTextContains('The step that processes payment is never requested.');
    $this->getSession()->getPage()->pressButton('Run the check');
    $this->assertTrue($this->assertSession()->waitForText('Check finished:', 120000), 'The batch reported the result of the check.');
    $this->assertSession()->pageTextNotContains('The check did not complete.');
    $pages = $this->container->get(PageRepository::class);
    $this->assertNotNull($pages->load('checkout.default.review'), 'The check recorded the review page.');
  }

}
