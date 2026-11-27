<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Controller\ReportController;
use Drupal\commerce_payment_page_integrity\Export\CsvWriter;
use Drupal\commerce_payment_page_integrity\Export\EvidenceExporter;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy;
use Drupal\commerce_payment_page_integrity\Policy\ReportEndpoint;
use Drupal\commerce_payment_page_integrity\Policy\ScriptAuthorizer;
use Drupal\Core\Database\Database;
use Symfony\Component\HttpFoundation\Request;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Guards the query counts and memory the budgets in the README depend on.
 *
 * Timings vary between machines, so the regression guards here are query
 * counts and memory; the measured timings are in the best-in-class report.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ScaleTest extends IntegrityKernelTestBase {

  /**
   * Items seeded.
   */
  private const int ITEMS = 5000;

  /**
   * Seeds a large inventory, history and alert table.
   */
  protected function seed(): void {
    $database = \Drupal::database();
    $now = \Drupal::time()->getCurrentTime();
    foreach (array_chunk(range(1, self::ITEMS), 500) as $chunk) {
      $scripts = $database->insert('cppi_script')->fields([
        'script_key',
        'type',
        'identifier',
        'status',
        'current_hash',
        'authorized_hash',
        'monitoring',
        'justification',
        'first_seen',
        'last_seen',
        'discovered_via',
      ]);
      $pages = $database->insert('cppi_script_page')->fields(['script_id', 'page_id', 'first_seen', 'last_seen']);
      $events = $database->insert('cppi_event')->fields(['created', 'type', 'script_id', 'uid', 'message', 'data']);
      foreach ($chunk as $i) {
        $identifier = 'modules/contrib/m' . $i . '/js/s.js';
        $hash = 'sha384-' . str_pad((string) $i, 64, 'A');
        $scripts->values([
          ObservedScript::keyFor(ScriptType::File, $identifier),
          'file',
          $identifier,
          $i % 10 ? 'authorized' : 'pending',
          $hash,
          $hash,
          'hash',
          'Reviewed.',
          $now,
          $now,
          'live',
        ]);
        $pages->values([$i, 'checkout.default.review', $now, $now]);
        for ($e = 0; $e < 10; $e++) {
          $events->values([$now, 'discovered', $i, 0, 'Seen.', '{}']);
        }
      }
      $scripts->execute();
      $pages->execute();
      $events->execute();
    }
  }

  /**
   * Page views stay query-free, listings and counts stay constant-query.
   */
  public function testBudgets(): void {
    $this->seed();
    $inventory = $this->container()->get(ScriptInventory::class);
    $authorizer = $this->container()->get(ScriptAuthorizer::class);

    // Warm the caches as the first payment page view after a change would.
    $authorizer->decide(new ObservedScript(ScriptType::External, 'https://warm.example.test/x.js'));
    Database::startLog('page_view');
    for ($i = 1; $i <= 60; $i++) {
      $authorizer->decide(new ObservedScript(ScriptType::External, 'https://cdn.example.test/' . $i . '.js'));
    }
    $inventory->authorizedInlineHashes();
    $inventory->authorizedExternalSources();
    $this->assertCount(0, Database::getLog('page_view'), 'Deciding for 60 scripts on a page view runs no queries once the map is cached.');

    Database::startLog('listing');
    $records = $inventory->list(['status' => ScriptStatus::Authorized->value], 50);
    $inventory->pageCounts(array_map(static fn ($record): int => $record->id, $records));
    $inventory->counts();
    $this->container()->get(AlertManager::class)->countUnresolved();
    $this->assertCount(50, $records);
    $this->assertLessThanOrEqual(6, count(Database::getLog('listing')), 'The scripts screen costs a constant number of queries, not one per row.');

    // The export streams: memory does not grow with 50,000 history rows.
    $exporter = $this->container()->get(EvidenceExporter::class);
    $before = memory_get_usage();
    $count = 0;
    foreach ($exporter->rows('history') as $row) {
      $count += $row !== [] ? 1 : 0;
      if ($count === 1000) {
        $before = memory_get_usage();
      }
    }
    $this->assertSame(self::ITEMS * 10, $count);
    $this->assertLessThan(4 * 1024 * 1024, memory_get_usage() - $before, 'Exporting 50,000 history rows does not hold them all in memory.');

    // The timings in the best-in-class report: written only when asked for,
    // because they describe a machine, not the code.
    $timings = $this->measure();
    $file = getenv('CPPI_BENCH');
    if (is_string($file) && $file !== '') {
      file_put_contents($file, json_encode($timings, JSON_PRETTY_PRINT));
    }
  }

  /**
   * Times the operations that run on page views, reports and admin screens.
   *
   * @return array<string, mixed>
   *   Timings in milliseconds, or microseconds where named so.
   */
  protected function measure(): array {
    $inventory = $this->container()->get(ScriptInventory::class);
    $admin = $this->createUser();
    $page = $this->page();
    $database = \Drupal::database();
    $results = [
      'database' => $database->driver() . ' ' . $database->version(),
      'php' => PHP_VERSION,
      'scripts' => self::ITEMS,
      'history_rows' => self::ITEMS * 10,
    ];

    // A realistic payment page: 40 local files, 15 provider and tag scripts,
    // 5 inline scripts, about 200 KB of markup.
    $html = '<!DOCTYPE html><html><head>';
    for ($i = 0; $i < 40; $i++) {
      $html .= '<script src="/core/misc/m' . $i . '.js?v=t1"></script>';
    }
    for ($i = 0; $i < 15; $i++) {
      $html .= '<script src="https://cdn' . $i . '.example.test/v3/sdk.js" async></script>';
    }
    for ($i = 0; $i < 5; $i++) {
      $html .= '<script>window.cppiBench' . $i . ' = ' . $i . ';</script>';
    }
    $html .= '</head><body>' . str_repeat('<div class="pane"><label>Card holder</label><input name="x" value=""><p>' . str_repeat('Lorem ipsum dolor sit amet. ', 6) . '</p></div>', 800) . '</body></html>';
    $results['page_bytes'] = strlen($html);
    $extractor = $this->container()->get(ScriptExtractor::class);
    $start = hrtime(TRUE);
    for ($i = 0; $i < 10; $i++) {
      $extraction = $extractor->extract($html, 'https://drupal.example.test/checkout/1/review', 'https://drupal.example.test/');
    }
    $results['extract_page_ms'] = round((hrtime(TRUE) - $start) / 1e7, 2);
    $results['extract_scripts_found'] = count($extraction->scripts);

    // Authorize the page's external and inline scripts, as a merchant would.
    $inventory->recordObservation($page, $extraction->scripts, 'live');
    foreach ($inventory->list(['page_id' => $page->id], NULL) as $record) {
      if ($record->type !== ScriptType::File) {
        $inventory->authorize($record->id, 'Needed by the made-up checkout.', $admin);
      }
    }

    // Observing the same page again: the steady state of live inventory.
    $start = hrtime(TRUE);
    for ($i = 0; $i < 10; $i++) {
      $inventory->recordObservation($page, $extraction->scripts, 'live');
    }
    $results['record_observation_60_scripts_ms'] = round((hrtime(TRUE) - $start) / 1e7, 2);

    // Per page view: the authorization decision for each script and the
    // policy header, with caches warm.
    $authorizer = $this->container()->get(ScriptAuthorizer::class);
    $authorizer->decide($extraction->scripts[0]);
    $start = hrtime(TRUE);
    for ($n = 0; $n < 100; $n++) {
      foreach ($extraction->scripts as $script) {
        $authorizer->decide($script);
      }
    }
    $results['decide_per_script_us'] = round((hrtime(TRUE) - $start) / 1e3 / (100 * count($extraction->scripts)), 2);
    $request = Request::create('https://drupal.example.test/checkout/1/review');
    $this->container()->get('request_stack')->push($request);
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $policy = $this->container()->get(PaymentPagePolicy::class);
    $policy->build($page, $request);
    Database::startLog('policy');
    $policy->build($page, $request);
    $this->assertCount(0, Database::getLog('policy'), 'Building the policy header runs no queries once caches are warm.');
    $start = hrtime(TRUE);
    for ($n = 0; $n < 1000; $n++) {
      $built = $policy->build($page, $request);
    }
    $results['policy_build_us'] = round((hrtime(TRUE) - $start) / 1e3 / 1000, 2);
    $this->container()->get('request_stack')->pop();
    $results['policy_header_bytes'] = strlen($built['primary']->headerValue()) + strlen((string) $built['companion']?->headerValue());

    // One violation report through the whole endpoint: signature, limits,
    // parsing, redaction and the aggregated write.
    $this->config('commerce_payment_page_integrity.settings')->set('reporting.global_limit', 1000000)->save();
    $controller = $this->container()->get('class_resolver')->getInstanceFromDefinition(ReportController::class);
    $signature = $this->container()->get(ReportEndpoint::class)->signature($page->id);
    $start = hrtime(TRUE);
    for ($i = 0; $i < 200; $i++) {
      $body = (string) json_encode([
        'csp-report' => [
          'document-uri' => 'https://drupal.example.test/checkout/1/review?coupon=FREE',
          'effective-directive' => 'script-src-elem',
          'blocked-uri' => 'https://evil' . ($i % 20) . '.example.test/c.js?cc=4111111111111111',
          'disposition' => 'enforce',
        ],
      ]);
      $report = Request::create('https://drupal.example.test/report', 'POST', [], [], [], [
        'CONTENT_TYPE' => 'application/csp-report',
        'REMOTE_ADDR' => '203.0.113.' . ($i % 50),
      ], $body);
      $status = $controller->receive($report, $page->id, $signature)->getStatusCode();
      $this->assertSame(204, $status);
    }
    $results['report_endpoint_ms'] = round((hrtime(TRUE) - $start) / 1e6 / 200, 3);

    // The scripts screen's queries at this size.
    $start = hrtime(TRUE);
    for ($i = 0; $i < 10; $i++) {
      $records = $inventory->list(['status' => ScriptStatus::Authorized->value], 50);
      $inventory->pageCounts(array_map(static fn ($record): int => $record->id, $records));
      $inventory->counts();
      $this->container()->get(AlertManager::class)->countUnresolved();
    }
    $results['scripts_screen_queries_ms'] = round((hrtime(TRUE) - $start) / 1e7, 2);

    // The largest export: every history row as CSV.
    $exporter = $this->container()->get(EvidenceExporter::class);
    $handle = fopen('php://temp', 'w+');
    assert(is_resource($handle));
    $peak = memory_get_peak_usage();
    $start = hrtime(TRUE);
    CsvWriter::writeRow($handle, $exporter->columns('history'));
    foreach ($exporter->rows('history') as $row) {
      CsvWriter::writeRow($handle, array_values($row));
    }
    $results['export_history_csv_s'] = round((hrtime(TRUE) - $start) / 1e9, 2);
    $results['export_history_csv_bytes'] = ftell($handle);
    $results['export_peak_memory_growth_mb'] = round(max(0, memory_get_peak_usage() - $peak) / 1048576, 2);
    fclose($handle);
    return $results;
  }

}
