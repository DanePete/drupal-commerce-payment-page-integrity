<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Report\ViolationRecorder;
use Drupal\commerce_payment_page_integrity\Report\ViolationReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests aggregation, alerting and caps for violation reports.
 */
#[CoversClass(ViolationRecorder::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ViolationRecorderTest extends IntegrityKernelTestBase {

  /**
   * The recorder.
   */
  protected ViolationRecorder $recorder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->recorder = $this->container()->get(ViolationRecorder::class);
  }

  /**
   * Builds a report.
   *
   * @param string $blocked
   *   The blocked resource.
   * @param string $disposition
   *   The disposition.
   */
  protected function report(string $blocked, string $disposition = 'enforce'): ViolationReport {
    return new ViolationReport('script-src-elem', $blocked, '', 1, 1, $disposition, '', '/checkout/1/review');
  }

  /**
   * Returns alert severities keyed by summary prefix.
   *
   * @return list<string>
   *   "type:severity" per alert, oldest first.
   */
  protected function alerts(): array {
    $alerts = array_reverse($this->container()->get(AlertManager::class)->list([], NULL));
    return array_map(static fn (array $alert): string => $alert['type'] . ':' . $alert['severity'], $alerts);
  }

  /**
   * Identical reports aggregate; new kinds alert by what they are.
   */
  public function testAggregationAndAlerts(): void {
    $page = $this->page();
    $base = 'https://shop.example.test/';
    // A pending script known to the inventory.
    $this->container()->get(ScriptInventory::class)->recordObservation($page, [new ObservedScript(ScriptType::File, 'modules/custom/tag/tag.js', 'sha384-' . str_repeat('A', 64))], 'live');

    $new = $this->recorder->record($page, [
      $this->report('https://evil.example.test/skim.js'),
      $this->report('https://evil.example.test/skim.js'),
      $this->report('https://shop.example.test/modules/custom/tag/tag.js', 'report'),
      $this->report('chrome-extension'),
    ], $base);
    $this->assertSame(3, $new);
    $rows = $this->recorder->list(['include_noise' => TRUE], NULL);
    $this->assertCount(3, $rows);
    $by_blocked = array_column($rows, NULL, 'blocked');
    // An unknown external URL keeps only its origin: its path is where a
    // skimmer puts what it steals.
    $this->assertSame(2, (int) $by_blocked['https://evil.example.test/…']['occurrences']);
    $this->assertSame(1, (int) $by_blocked['chrome-extension']['noise']);
    $this->assertCount(2, $this->recorder->list([], NULL), 'Browser extension noise is hidden by default.');

    $this->assertSame([
      'initial_inventory:notice',
      'violation:warning',
      'violation:notice',
    ], $this->alerts(), 'An unknown script is a warning, a script awaiting review a notice, extension noise nothing.');

    // The same reports again add counts, not alerts.
    $this->assertSame(0, $this->recorder->record($page, [$this->report('https://evil.example.test/skim.js')], $base));
    $this->assertCount(3, $this->alerts());
  }

  /**
   * A kind seen again after its alert was resolved alerts again.
   *
   * Inline scripts of a page all share one kind (the browser reports
   * "inline", not the script), so without this a resolved alert would
   * silence every later inline skimmer on that page.
   */
  public function testRecurrenceAfterResolveAlertsAgain(): void {
    $page = $this->page();
    $base = 'https://shop.example.test/';
    $alerts = $this->container()->get(AlertManager::class);
    $this->recorder->record($page, [$this->report('inline')], $base);
    $open = $alerts->list(['type' => 'violation', 'status' => 'unresolved'], NULL);
    $this->assertCount(1, $open);

    // While the alert is open, repeats are counted on it.
    $this->recorder->record($page, [$this->report('inline')], $base);
    $this->assertSame(2, (int) ($alerts->load((int) $open[0]['id'])['occurrences'] ?? 0));

    // Someone resolves it; the skimmer comes back.
    $alerts->respond((int) $open[0]['id'], 'resolved', 'Removed the block that added it.', $this->createUser());
    $this->recorder->record($page, [$this->report('inline')], $base);
    $this->assertCount(1, $alerts->list(['type' => 'violation', 'status' => 'unresolved'], NULL), 'The recurrence raised a new alert.');
  }

  /**
   * A full table makes room for a new kind instead of refusing it.
   */
  public function testFullTable(): void {
    $page = $this->page();
    $database = \Drupal::database();
    $insert = $database->insert('cppi_violation')->fields([
      'report_key',
      'page_id',
      'directive',
      'blocked',
      'disposition',
      'first_seen',
      'last_seen',
    ]);
    for ($i = 0; $i < ViolationRecorder::MAX_ROWS; $i++) {
      $blocked = 'https://x' . $i . '.example.test/…';
      $insert->values(['seed' . $i, $page->id, 'script-src', $blocked, 'enforce', 1, $i < 100 ? 1 : 2]);
    }
    $insert->execute();
    $this->assertSame(1, $this->recorder->record($page, [$this->report('https://evil.example.test/a.js')], 'https://shop.example.test/', 'sender'));
    $this->assertLessThanOrEqual(ViolationRecorder::MAX_ROWS, $this->recorder->rowCount());
    $this->assertSame(1, (int) Query::run($database->select('cppi_violation', 'v')->condition('blocked', 'https://evil.example.test/…')->countQuery())->fetchField());
    $this->assertSame(0, (int) Query::run($database->select('cppi_violation', 'v')->condition('report_key', 'seed0')->countQuery())->fetchField(), 'The least recently seen kinds made room.');
    $this->assertContains('violation:warning', $this->alerts());
  }

  /**
   * One sender's new kinds are limited per hour; the rest are only counted.
   */
  public function testSenderAllowance(): void {
    $page = $this->page();
    $reports = [];
    for ($i = 0; $i < ViolationRecorder::SENDER_NEW_KINDS + 5; $i++) {
      $reports[] = $this->report('https://made-up' . $i . '.example.test/x.js');
    }
    $this->assertSame(ViolationRecorder::SENDER_NEW_KINDS, $this->recorder->record($page, $reports, 'https://shop.example.test/', 'one-sender'));
    $flood = Query::run(\Drupal::database()->select('cppi_violation', 'v')->fields('v', ['occurrences'])->condition('directive', 'flood'))->fetchField();
    $this->assertSame(5, (int) $flood);
    $this->assertContains('violation_flood:warning', $this->alerts());
    // Another sender still gets through.
    $this->assertSame(1, $this->recorder->record($page, [$this->report('https://another.example.test/x.js')], 'https://shop.example.test/', 'another-sender'));
  }

  /**
   * Retention removes old rows.
   */
  public function testPurge(): void {
    $page = $this->page();
    $this->recorder->record($page, [$this->report('https://evil.example.test/a.js')], 'https://shop.example.test/');
    \Drupal::database()->update('cppi_violation')->fields(['last_seen' => 100])->execute();
    $this->recorder->record($page, [$this->report('https://other.example.test/b.js')], 'https://shop.example.test/');
    $this->assertSame(1, $this->recorder->purge(200));
    $this->assertSame(1, $this->recorder->rowCount());
  }

  /**
   * A violation of another directive is worded and rated by what it is.
   *
   * With the csp module merged, images, styles and connections of the site's
   * own policy report here too; none of them is "an unauthorized script".
   */
  public function testOtherDirectivesAreNotScripts(): void {
    $page = $this->page();
    $report = new ViolationReport('img-src', 'https://img.example.test/logo.png', '', 1, 1, 'enforce', '', '/checkout/1/review');
    $this->recorder->record($page, [$report], 'https://shop.example.test/');
    $alerts = array_values(array_filter(
      $this->container()->get(AlertManager::class)->list(['type' => 'violation'], NULL),
      static fn (array $alert): bool => str_contains((string) $alert['summary'], 'img-src'),
    ));
    $this->assertCount(1, $alerts);
    $this->assertSame('notice', $alerts[0]['severity']);
    $this->assertStringNotContainsString('Unauthorized script', (string) $alerts[0]['summary']);
    $this->assertStringContainsString('was blocked', (string) $alerts[0]['summary']);
  }

}
