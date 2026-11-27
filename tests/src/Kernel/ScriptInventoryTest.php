<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\Inventory\ContentChangedException;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptRecord;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Policy\ScriptAuthorizer;
use Drupal\Core\Database\Database;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the script inventory: discovery, authorization and change detection.
 */
#[CoversClass(ScriptInventory::class)]
#[CoversClass(ScriptRecord::class)]
#[CoversClass(ScriptAuthorizer::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ScriptInventoryTest extends IntegrityKernelTestBase {

  /**
   * The inventory.
   */
  protected ScriptInventory $inventory;

  /**
   * The reviewer.
   */
  protected UserInterface $reviewer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->inventory = $this->container()->get(ScriptInventory::class);
    $reviewer = $this->createUser(['authorize payment page scripts']);
    assert($reviewer instanceof UserInterface);
    $this->reviewer = $reviewer;
  }

  /**
   * Returns the alerts as type => occurrences.
   *
   * @return array<string, int>
   *   Alert types.
   */
  protected function alerts(): array {
    $alerts = [];
    foreach ($this->container()->get(AlertManager::class)->list([], NULL) as $alert) {
      $alerts[$alert['type'] . ':' . $alert['status']] = (int) $alert['occurrences'];
    }
    ksort($alerts);
    return $alerts;
  }

  /**
   * First sightings, review, then a new script and a changed one.
   */
  public function testLifecycle(): void {
    $page = $this->page();
    $file = new ObservedScript(ScriptType::File, 'modules/contrib/pay/js/pay.js', 'sha384-' . str_repeat('A', 64));
    $external = new ObservedScript(ScriptType::External, 'https://js.example.test/v3/');
    $inline = new ObservedScript(ScriptType::Inline, Integrity::hash('init()'), Integrity::hash('init()'), 'init()');

    $result = $this->inventory->recordObservation($page, [$file, $external, $inline], 'live');
    $this->assertCount(3, $result['new']);
    $this->assertCount(3, $result['unauthorized']);
    $this->assertSame(['initial_inventory:open' => 3], $this->alerts(), 'Before any review, one notice stands for the whole first inventory.');

    $record = $this->inventory->loadByKey($file->key());
    $this->assertNotNull($record);
    $this->assertSame(ScriptStatus::Pending, $record->status);
    $this->assertSame('live', $record->discoveredVia);
    $this->assertSame([
      ['page_id' => 'checkout.default.review', 'first_seen' => $record->firstSeen, 'last_seen' => $record->lastSeen],
    ], $this->inventory->pagesFor($record->id));

    // Authorize; the authorization is bound to the content seen.
    $this->inventory->authorize($record->id, 'Payment SDK loader for the card form.', $this->reviewer);
    $record = $this->inventory->load($record->id);
    $this->assertNotNull($record);
    $this->assertSame(ScriptStatus::Authorized, $record->status);
    $this->assertSame($file->hash, $record->authorizedHash);
    $this->assertSame((int) $this->reviewer->id(), $record->authorizedBy);
    $this->assertGreaterThan(0, $record->authorizedAt);
    $this->assertSame('Payment SDK loader for the card form.', $record->justification);
    $this->assertFalse($record->isChanged());

    // After the first review, a new script is an alert of its own.
    $skimmer = new ObservedScript(ScriptType::External, 'https://evil.example.test/skim.js');
    $this->inventory->recordObservation($page, [$file, $skimmer], 'probe');
    $alerts = $this->alerts();
    $this->assertSame(1, $alerts['unauthorized_script:open']);

    // The authorized file changes.
    $changed = $file->withHash('sha384-' . str_repeat('B', 64));
    $result = $this->inventory->recordObservation($page, [$changed], 'probe');
    $this->assertSame([$record->id], $result['changed']);
    $record = $this->inventory->load($record->id);
    $this->assertNotNull($record);
    $this->assertTrue($record->isChanged());
    $this->assertSame(1, $this->alerts()['script_changed:open']);
    $this->assertSame(1, $this->inventory->counts()['changed']);
    $this->assertCount(1, $this->inventory->list(['changed' => TRUE]));

    // Seen again unchanged: no new alert, the open one counts it once more.
    $this->inventory->recordObservation($page, [$changed], 'probe');
    $this->assertSame(1, $this->alerts()['script_changed:open']);

    // Re-authorizing resolves the change alert.
    $this->inventory->authorize($record->id, 'Vendor release 3.2, reviewed against its changelog.', $this->reviewer);
    $alerts = $this->alerts();
    $this->assertArrayNotHasKey('script_changed:open', $alerts);
    $this->assertSame(1, $alerts['script_changed:resolved']);
    $record = $this->inventory->load($record->id);
    $this->assertNotNull($record);
    $this->assertSame($changed->hash, $record->authorizedHash);

    // A missing hash (an external script seen only in markup) is no change.
    $result = $this->inventory->recordObservation($page, [$external], 'live');
    $this->assertSame([], $result['changed']);

    $events = array_column($this->container()->get(EventLog::class)->load(['script_id' => $record->id], 50), 'type');
    $this->assertSame(['authorized', 'content_changed', 'authorized', 'discovered'], array_values(array_filter($events, static fn (string $type): bool => !str_starts_with($type, 'alert_'))));
  }

  /**
   * Rejecting and revoking.
   */
  public function testRejectAndRevoke(): void {
    $page = $this->page();
    $script = new ObservedScript(ScriptType::External, 'https://ads.example.test/tag.js');
    $this->inventory->recordObservation($page, [$script], 'live');
    $record = $this->inventory->loadByKey($script->key());
    $this->assertNotNull($record);

    $this->inventory->reject($record->id, 'Advertising tag; payment pages do not need it.', $this->reviewer);
    $this->assertSame(ScriptStatus::Rejected, $this->inventory->load($record->id)?->status);
    $this->inventory->recordObservation($page, [$script], 'live');
    $this->assertSame(1, $this->alerts()['rejected_script:open'], 'A rejected script that comes back is an alert.');

    $this->inventory->authorize($record->id, 'Needed after all for consent mode.', $this->reviewer);
    $this->inventory->revoke($record->id, 'The consent vendor changed.', $this->reviewer);
    $record = $this->inventory->load($record->id);
    $this->assertNotNull($record);
    $this->assertSame(ScriptStatus::Pending, $record->status);
    $this->assertNull($record->authorizedHash);

    $this->expectException(\InvalidArgumentException::class);
    $this->inventory->authorize($record->id, '   ', $this->reviewer);
  }

  /**
   * The authorization map drives the nonce and integrity decisions.
   */
  public function testAuthorizationMapAndDecisions(): void {
    $page = $this->page();
    $path = 'core/misc/drupal.js';
    $disk_hash = Integrity::hash((string) file_get_contents($this->root . '/' . $path));
    $local = new ObservedScript(ScriptType::File, $path, $disk_hash);
    $sdk = new ObservedScript(ScriptType::External, 'https://js.example.test/v3/', 'sha384-' . str_repeat('C', 64));
    $pinned = new ObservedScript(ScriptType::External, 'https://cdn.example.test/lib-1.2.3.min.js', 'sha384-' . str_repeat('D', 64));
    $inline = new ObservedScript(ScriptType::Inline, Integrity::hash('a()'), Integrity::hash('a()'));
    $this->inventory->recordObservation($page, [$local, $sdk, $pinned, $inline], 'probe');

    foreach ([$local, $inline] as $script) {
      $this->inventory->authorize((int) $this->inventory->loadByKey($script->key())?->id, 'Drupal core and checkout behavior.', $this->reviewer);
    }
    $this->inventory->authorize((int) $this->inventory->loadByKey($sdk->key())?->id, 'Payment SDK, updated by the vendor in place.', $this->reviewer, ['monitoring' => 'origin']);
    $this->inventory->authorize((int) $this->inventory->loadByKey($pinned->key())?->id, 'Versioned library pinned to its published hash.', $this->reviewer, ['sri_hash' => $pinned->hash]);

    $this->assertSame([$inline->identifier], $this->inventory->authorizedInlineHashes());
    $this->assertSame(['https://cdn.example.test/lib-1.2.3.min.js', 'https://js.example.test/v3/'], $this->inventory->authorizedExternalSources(), 'A script is allowed at its own address, not everything its host serves.');

    // Served from cache: deciding for a page of scripts costs no queries.
    $authorizer = $this->container()->get(ScriptAuthorizer::class);
    $authorizer->decide($local);
    Database::startLog('decisions');
    $decision = $authorizer->decide($local);
    $this->assertSame([], Database::getLog('decisions'), 'Decisions read the cached authorization map.');
    $this->assertTrue($decision['allowed']);
    $this->assertSame($disk_hash, $decision['integrity']);

    $decision = $authorizer->decide(new ObservedScript(ScriptType::External, 'https://js.example.test/v3/'));
    $this->assertTrue($decision['allowed']);
    $this->assertNull($decision['integrity'], 'An SDK the vendor updates in place is not pinned.');
    $decision = $authorizer->decide(new ObservedScript(ScriptType::External, 'https://cdn.example.test/lib-1.2.3.min.js'));
    $this->assertSame($pinned->hash, $decision['integrity']);
    $this->assertTrue($decision['crossorigin']);
    $this->assertFalse($authorizer->decide(new ObservedScript(ScriptType::External, 'https://evil.example.test/x.js'))['allowed']);
    $this->assertFalse($authorizer->decide(new ObservedScript(ScriptType::File, 'core/misc/ajax.js'))['allowed']);

    // Origin-only monitoring never reports content changes.
    $result = $this->inventory->recordObservation($page, [$sdk->withHash('sha384-' . str_repeat('E', 64))], 'probe');
    $this->assertCount(1, $result['changed'], 'The content change is recorded in the history.');
    $this->assertArrayNotHasKey('script_changed:open', $this->alerts(), 'But it is not alerted.');

    // An invalid pin is refused.
    $this->expectException(\InvalidArgumentException::class);
    $this->inventory->authorize((int) $this->inventory->loadByKey($pinned->key())?->id, 'Pinned library.', $this->reviewer, ['sri_hash' => "sha384-x' 'unsafe-inline"]);
  }

  /**
   * Inline scripts with per-customer data stop being recorded one by one.
   */
  public function testDynamicInlineCap(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('inventory.max_pending_inline', 3)->save();
    $page = $this->page();
    for ($i = 0; $i < 10; $i++) {
      $content = 'dataLayer.push({customer: ' . $i . '});';
      $this->inventory->recordObservation($page, [new ObservedScript(ScriptType::Inline, Integrity::hash($content), Integrity::hash($content), $content)], 'live');
    }
    $this->assertSame(3, $this->inventory->counts()['pending']);
    $this->assertSame(7, $this->alerts()['dynamic_inline_script:open']);
  }

  /**
   * Filters and counts used by the listings.
   */
  public function testListingsAndCounts(): void {
    $this->inventory->recordObservation($this->page('checkout.default.review'), [
      new ObservedScript(ScriptType::File, 'a.js', 'sha384-' . str_repeat('A', 64)),
      new ObservedScript(ScriptType::External, 'https://a.example.test/a.js'),
    ], 'live');
    $this->inventory->recordObservation($this->page('checkout.default.order_information'), [
      new ObservedScript(ScriptType::File, 'a.js', 'sha384-' . str_repeat('A', 64)),
      new ObservedScript(ScriptType::File, 'b.js', 'sha384-' . str_repeat('B', 64)),
    ], 'live');
    $this->assertCount(3, $this->inventory->list([], NULL));
    $this->assertCount(2, $this->inventory->list(['type' => 'file'], NULL));
    $this->assertCount(2, $this->inventory->list(['page_id' => 'checkout.default.order_information'], NULL));
    $ids = array_map(static fn (ScriptRecord $record): int => $record->id, $this->inventory->list([], NULL));
    $counts = $this->inventory->pageCounts($ids);
    $a = $this->inventory->loadByKey(ObservedScript::keyFor(ScriptType::File, 'a.js'));
    $this->assertSame(2, $counts[(int) $a?->id]);
    $this->assertSame(['pending' => 3, 'authorized' => 0, 'rejected' => 0, 'changed' => 0], $this->inventory->counts());
    $this->assertSame([], $this->inventory->pageCounts([]));

    // Base64 hashes that differ only in letter case are different content.
    // MySQL's default collations compare text case-insensitively, so this
    // holds only because the hash columns are binary; it runs on every
    // database the test suite runs on.
    $this->inventory->authorize((int) $a?->id, 'Needed by the made-up checkout.', $this->reviewer);
    $this->inventory->recordObservation($this->page('checkout.default.review'), [
      new ObservedScript(ScriptType::File, 'a.js', 'sha384-' . str_repeat('a', 64)),
    ], 'live');
    $this->assertSame(1, $this->inventory->counts()['changed']);
    $this->assertSame(['a.js'], array_map(static fn (ScriptRecord $record): string => $record->identifier, $this->inventory->list(['changed' => TRUE], NULL)));
  }

  /**
   * A source added by hand is authorized, origin-monitored and logged.
   */
  public function testAddExternal(): void {
    $id = $this->inventory->addExternal('https://m.example.test/', 'Fraud detection frame loaded by the payment SDK.', $this->reviewer);
    $record = $this->inventory->load($id);
    $this->assertNotNull($record);
    $this->assertSame(ScriptStatus::Authorized, $record->status);
    $this->assertSame('origin', $record->monitoring);
    $this->assertSame('manual', $record->discoveredVia);
    $this->assertSame(['https://m.example.test'], $this->inventory->authorizedExternalSources());
    $types = array_column($this->container()->get(EventLog::class)->load(['script_id' => $id], 10), 'type');
    $this->assertContains('added', $types);
    $this->assertContains('authorized', $types);
  }

  /**
   * An alert is never closed by the system: a cleared condition stays open.
   *
   * A skimmer that is present for a few hours and then removed must not
   * erase its own alerts from the unresolved count.
   */
  public function testClearedConditionStaysOpenUntilPersonAnswers(): void {
    $page = $this->page();
    $file = new ObservedScript(ScriptType::File, 'modules/contrib/pay/js/pay.js', 'sha384-' . str_repeat('A', 64));
    $this->inventory->recordObservation($page, [$file], 'live');
    $record = $this->inventory->loadByKey($file->key());
    $this->assertNotNull($record);
    $this->inventory->authorize($record->id, 'Payment SDK loader for the card form.', $this->reviewer);
    $alerts = $this->container()->get(AlertManager::class);

    // Tampered for a while.
    $this->inventory->recordObservation($page, [$file->withHash('sha384-' . str_repeat('E', 64))], 'live');
    $this->assertSame(1, $alerts->countUnresolved()['warning']);

    // Restored: the alert is marked as cleared, and still needs an answer.
    $this->inventory->recordObservation($page, [$file], 'live');
    $list = $alerts->list(['type' => 'script_changed'], NULL);
    $this->assertCount(1, $list);
    $this->assertSame('open', $list[0]['status'], 'The system did not resolve it.');
    $this->assertGreaterThan(0, (int) $list[0]['cleared_at'], 'It says when the condition cleared.');
    $this->assertSame(0, (int) ($list[0]['responded_by'] ?? 0));
    $this->assertSame(1, $alerts->countUnresolved()['warning'], 'It still counts as unresolved.');

    // The condition comes back: the alert is current again.
    $this->inventory->recordObservation($page, [$file->withHash('sha384-' . str_repeat('E', 64))], 'live');
    $list = $alerts->list(['type' => 'script_changed'], NULL);
    $this->assertCount(1, $list);
    $this->assertSame(0, (int) $list[0]['cleared_at']);

    // Only a person closes it.
    $alerts->respond((int) $list[0]['id'], 'resolved', 'The vendor re-released the file; checked.', $this->reviewer);
    $this->assertSame(0, $alerts->countUnresolved()['warning']);
  }

  /**
   * What is authorized is the content that was reviewed, not what is current.
   */
  public function testAuthorizationRefusesContentNobodyReviewed(): void {
    $page = $this->page();
    $url = 'https://vendor.example.test/widget.js';
    $a = new ObservedScript(ScriptType::External, $url, 'sha384-' . str_repeat('A', 64));
    $this->inventory->recordObservation($page, [$a], 'live');
    $record = $this->inventory->loadByKey($a->key());
    $this->assertNotNull($record);

    // The check downloads a different version while the form is open.
    $this->inventory->recordObservation($page, [$a->withHash('sha384-' . str_repeat('B', 64))], 'probe');
    $this->assertArrayHasKey('pending_script_changed:open', $this->alerts(), 'A change while a script awaits review is an alert, not only a history row.');
    try {
      $this->inventory->authorize($record->id, 'Widget the provider hosts for the card form.', $this->reviewer, ['expected_hash' => $a->hash]);
      $this->fail('Authorizing content nobody reviewed must be refused.');
    }
    catch (ContentChangedException) {
      // Expected.
    }
    $refused = $this->inventory->load($record->id);
    $this->assertNotNull($refused);
    $this->assertSame(ScriptStatus::Pending, $refused->status);
    $this->assertNull($refused->authorizedHash);

    $this->inventory->authorize($record->id, 'Widget the provider hosts for the card form.', $this->reviewer, ['expected_hash' => 'sha384-' . str_repeat('B', 64)]);
    $this->assertSame('sha384-' . str_repeat('B', 64), $this->inventory->load($record->id)?->authorizedHash);
  }

  /**
   * The first download of a script authorized by address is not trusted.
   */
  public function testFirstDownloadIsNotBoundToTheAuthorization(): void {
    $page = $this->page();
    $url = 'https://js.example.test/v3/sdk.js';
    $this->inventory->addExternal($url, 'Payment SDK of the provider, loaded on the review step.', $this->reviewer);
    $record = $this->inventory->loadByKey((new ObservedScript(ScriptType::External, $url))->key());
    $this->assertNotNull($record);
    $this->inventory->authorize($record->id, 'Payment SDK of the provider, loaded on the review step.', $this->reviewer, ['monitoring' => 'hash']);
    $this->assertNull($this->inventory->load($record->id)?->authorizedHash, 'Nothing was reviewed, so nothing is pinned.');

    // The check downloads it. If the vendor or the path was compromised
    // before this moment, the skimmer must not become the authorized version.
    $downloaded = new ObservedScript(ScriptType::External, $url, 'sha384-' . str_repeat('C', 64));
    $this->inventory->recordObservation($page, [$downloaded], 'probe');
    $record = $this->inventory->load($record->id);
    $this->assertNotNull($record);
    $this->assertSame($downloaded->hash, $record->currentHash);
    $this->assertNull($record->authorizedHash, 'The first download did not become the authorized version.');
    $this->assertTrue($record->needsConfirmation());
    $this->assertSame(1, $this->alerts()['content_unconfirmed:open'], 'Someone is asked to confirm it.');

    // The person confirms what they were shown.
    $this->inventory->authorize($record->id, 'Content reviewed against the vendor\'s published version.', $this->reviewer, ['expected_hash' => $downloaded->hash]);
    $this->assertSame($downloaded->hash, $this->inventory->load($record->id)?->authorizedHash);
    $this->assertFalse($this->inventory->load($record->id)?->needsConfirmation());
    $this->assertArrayNotHasKey('content_unconfirmed:open', $this->alerts());
  }

  /**
   * A vendor URL with a per-view value cannot fill the inventory.
   */
  public function testQueryStringVariantsAreCapped(): void {
    $page = $this->page();
    $variants = [];
    for ($i = 0; $i < ScriptInventory::MAX_PENDING_EXTERNAL + 10; $i++) {
      $variants[] = new ObservedScript(ScriptType::External, 'https://tag.example.test/t.js?t=' . (1700000000 + $i));
    }
    $this->inventory->recordObservation($page, $variants, 'live');
    $this->assertSame(ScriptInventory::MAX_PENDING_EXTERNAL, $this->inventory->counts()['pending'], 'Only the first variants are recorded.');
    $this->assertCount(1, $this->container()->get(AlertManager::class)->list(['type' => 'dynamic_external_script'], NULL), 'One alert says what is wrong.');

    // One decision covers every variant, the ones in the inventory included.
    $first = $this->inventory->list(['type' => 'external'], NULL)[0];
    $this->inventory->authorizeAnyQuery($first->id, 'Tag manager; the value in the query changes on every view.', $this->reviewer);
    $this->assertSame(0, $this->inventory->counts()['pending']);
    $result = $this->inventory->recordObservation($page, [new ObservedScript(ScriptType::External, 'https://tag.example.test/t.js?t=1799999999')], 'live');
    $this->assertSame([], $result['new'], 'A new variant is the same item.');
    $this->assertSame([], $result['unauthorized']);
  }

}
