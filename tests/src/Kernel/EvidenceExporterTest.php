<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Export\EvidenceExporter;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Report\ViolationRecorder;
use Drupal\commerce_payment_page_integrity\Report\ViolationReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the assessor evidence datasets.
 */
#[CoversClass(EvidenceExporter::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class EvidenceExporterTest extends IntegrityKernelTestBase {

  /**
   * Every dataset carries who decided what, when, and why.
   */
  public function testDatasets(): void {
    $reviewer = $this->createUser([], 'jane.reviewer');
    $page = $this->page();
    $inventory = $this->container()->get(ScriptInventory::class);
    $file = new ObservedScript(ScriptType::File, 'modules/contrib/pay/js/pay.js', Integrity::hash('v1'));
    $inventory->recordObservation($page, [
      $file,
      new ObservedScript(ScriptType::External, 'https://ads.example.test/tag.js'),
    ], 'probe');
    $record = $inventory->loadByKey($file->key());
    $this->assertNotNull($record);
    $inventory->authorize($record->id, 'Loads the card form of the payment provider.', $reviewer);
    $inventory->recordObservation($page, [$file->withHash(Integrity::hash('v2'))], 'probe');

    $alerts = $this->container()->get(AlertManager::class);
    $alert_id = $alerts->raise('violation', 'x', AlertSeverity::Warning, '=HYPERLINK("https://evil.example.test")', [], $page->id, NULL);
    $alerts->respond($alert_id, 'resolved', 'Fabricated report; no such script was served.', $reviewer);
    $this->container()->get(ViolationRecorder::class)->record($page, [new ViolationReport('script-src-elem', 'https://evil.example.test/skim.js', '', 0, 0, 'enforce', '', '/checkout/1/review')], 'https://shop.example.test/');
    $this->container()->get(PageRepository::class)->setBaseline($page->id, $page->label, ['x-frame-options' => ['DENY']], NULL);

    $this->config('commerce_payment_page_integrity.settings')->set('monitor.interval', 1209600)->set('monitor.risk_analysis_reference', 'TRA-2026-04, security wiki')->save();
    $exporter = $this->container()->get(EvidenceExporter::class);
    $rows = [];
    foreach (EvidenceExporter::DATASETS as $dataset) {
      $rows[$dataset] = iterator_to_array($exporter->rows($dataset), FALSE);
      foreach ($rows[$dataset] as $row) {
        $this->assertSame($exporter->columns($dataset), array_keys($row), $dataset . ' rows match their columns.');
      }
    }

    $inventory_row = array_column($rows['inventory'], NULL, 'identifier')['modules/contrib/pay/js/pay.js'];
    $this->assertSame('authorized', $inventory_row['status']);
    $this->assertSame('Loads the card form of the payment provider.', $inventory_row['justification']);
    $this->assertSame('jane.reviewer', $inventory_row['decided_by']);
    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $inventory_row['decided_at']);
    $this->assertSame(Integrity::hash('v1'), $inventory_row['authorized_hash']);
    $this->assertSame(Integrity::hash('v2'), $inventory_row['current_hash']);
    $this->assertTrue($inventory_row['content_changed']);
    $this->assertSame('checkout.default.review', $inventory_row['pages']);
    $this->assertStringContainsString('Subresource Integrity', (string) $inventory_row['integrity_method']);
    $this->assertSame('', array_column($rows['inventory'], NULL, 'identifier')['https://ads.example.test/tag.js']['decided_by']);

    $history_types = array_column($rows['history'], 'type');
    foreach (['discovered', 'authorized', 'content_changed', 'alert_raised', 'alert_resolved', 'baseline_recorded'] as $type) {
      $this->assertContains($type, $history_types);
    }

    $alert_row = array_column($rows['alerts'], NULL, 'id')[$alert_id];
    $this->assertSame('resolved', $alert_row['status']);
    $this->assertSame('jane.reviewer', $alert_row['responded_by']);
    $this->assertSame('Fabricated report; no such script was served.', $alert_row['response_note']);
    $this->assertSame('=HYPERLINK("https://evil.example.test")', $alert_row['summary'], 'Rows hold raw values; CSV escaping happens on output.');

    $this->assertSame('https://evil.example.test/…', $rows['violations'][0]['blocked'], 'A URL nobody authorized is kept as its origin: the path can carry anything.');

    $page_row = array_column($rows['pages'], NULL, 'page_id')['checkout.default.review'];
    $this->assertFalse($page_row['baseline_reviewed']);
    $this->assertSame('system (unreviewed)', $page_row['baseline_by']);

    $context = $exporter->context();
    $this->assertSame('inventory', $context['policy_mode']);
    $this->assertSame(1209600, $context['check_interval_seconds']);
    $this->assertSame('TRA-2026-04, security wiki', $context['targeted_risk_analysis']);
    $this->assertContains('checkout.default.review', $context['payment_pages']);
  }

}
