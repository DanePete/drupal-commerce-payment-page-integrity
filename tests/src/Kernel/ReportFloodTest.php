<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Controller\ReportController;
use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Policy\ReportEndpoint;
use Drupal\Core\Test\AssertMailTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Forged reports cannot bury a real one or hold back a critical alert.
 *
 * The report endpoint is open by design and its address is in every policy
 * header, so anyone can send reports. This replays the flood an independent
 * review used against the first version: four clients, each sending the
 * limit of requests with fifty made-up reports apiece.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ReportFloodTest extends IntegrityKernelTestBase {

  use AssertMailTrait;

  /**
   * Posts one Reporting API batch from a client address.
   *
   * @param \Drupal\commerce_payment_page_integrity\Controller\ReportController $controller
   *   The endpoint.
   * @param string $signature
   *   The page's signature.
   * @param string $client
   *   The client address.
   * @param list<string> $blocked
   *   The blocked URLs, one report each.
   */
  protected function post(ReportController $controller, string $signature, string $client, array $blocked): int {
    $reports = [];
    foreach ($blocked as $url) {
      $reports[] = [
        'type' => 'csp-violation',
        'url' => 'https://drupal.example.test/checkout/1/review',
        'body' => [
          'documentURL' => 'https://drupal.example.test/checkout/1/review',
          'blockedURL' => $url,
          'effectiveDirective' => 'script-src-elem',
          'disposition' => 'enforce',
        ],
      ];
    }
    $request = Request::create('https://drupal.example.test/report', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/reports+json',
      'REMOTE_ADDR' => $client,
    ], (string) json_encode($reports));
    return $controller->receive($request, 'checkout.default.review', $signature)->getStatusCode();
  }

  /**
   * The flood is contained; the real report and the critical alert get out.
   */
  public function testFlood(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('alerts.emails', ['security@example.test'])->save();
    $controller = $this->container()->get('class_resolver')->getInstanceFromDefinition(ReportController::class);
    $signature = $this->container()->get(ReportEndpoint::class)->signature('checkout.default.review');
    $database = \Drupal::database();

    $statuses = [];
    foreach (['198.51.100.1', '198.51.100.2', '198.51.100.3', '198.51.100.4'] as $c => $client) {
      for ($r = 0; $r < 61; $r++) {
        $blocked = [];
        for ($n = 0; $n < 50; $n++) {
          $blocked[] = 'https://forged' . $c . '-' . $r . '-' . $n . '.example.test/x.js';
        }
        $status = $this->post($controller, $signature, $client, $blocked);
        $statuses[$status] = ($statuses[$status] ?? 0) + 1;
      }
    }
    $this->assertSame(4, $statuses[429] ?? 0, 'Each client is limited to its requests per minute.');
    $rows = (int) Query::run($database->select('cppi_violation', 'v')->countQuery())->fetchField();
    $this->assertLessThanOrEqual(200, $rows, 'A handful of clients cannot fill the report table.');
    // Every key fits its column: SQLite lets a longer one through, MariaDB and
    // PostgreSQL refuse it.
    foreach (Query::run($database->select('cppi_violation', 'v')->fields('v', ['report_key']))->fetchCol() as $key) {
      $this->assertLessThanOrEqual(64, strlen((string) $key), 'The key of a report row fits its column.');
    }
    $violation_alerts = count($this->container()->get(AlertManager::class)->list(['type' => 'violation'], NULL));
    $this->assertLessThanOrEqual(100, $violation_alerts, 'Nor can they raise thousands of alerts.');

    // A real browser reports the real skimmer.
    $this->assertSame(204, $this->post($controller, $signature, '203.0.113.9', ['https://skimmer.example.test/collect.js']));
    $stored = (int) Query::run($database->select('cppi_violation', 'v')->condition('blocked', 'https://skimmer.example.test/%', 'LIKE')->countQuery())->fetchField();
    $this->assertSame(1, $stored, 'The real report is stored.');
    $skimmer_alerts = array_filter(
      $this->container()->get(AlertManager::class)->list(['type' => 'violation'], NULL),
      static fn (array $alert): bool => str_contains((string) $alert['summary'], 'skimmer.example.test'),
    );
    $this->assertCount(1, $skimmer_alerts, 'The real report raised an alert.');

    // A critical alert is emailed at once, whatever the flood used up.
    $before = count($this->getMails());
    $critical = $this->container()->get(AlertManager::class)->raise('policy_missing', 'checkout.default.review', AlertSeverity::Critical, 'The payment page policy is missing.', [], 'checkout.default.review');
    $this->assertCount($before + 1, $this->getMails(), 'The critical alert was emailed immediately.');
    $this->assertSame(1, (int) ($this->container()->get(AlertManager::class)->load($critical)['notified'] ?? 0));

    // The next digest leads with the most severe and includes the real report.
    $this->container()->get(AlertManager::class)->sendDigest();
    $skimmer = reset($skimmer_alerts);
    $notified = (int) ($this->container()->get(AlertManager::class)->load((int) $skimmer['id'])['notified'] ?? 0);
    $this->assertSame(1, $notified, 'The real report reached a person in the first digest.');
    $this->assertCount(1, $this->container()->get(AlertManager::class)->list(['type' => 'violation_flood'], NULL), 'The flood itself raised one alert.');
  }

  /**
   * Once many senders use up the site's allowance, a new sender still gets in.
   */
  public function testReserve(): void {
    $controller = $this->container()->get('class_resolver')->getInstanceFromDefinition(ReportController::class);
    $signature = $this->container()->get(ReportEndpoint::class)->signature('checkout.default.review');
    $database = \Drupal::database();
    // Twenty-one senders, twenty new kinds each: more than the site's 400.
    for ($c = 1; $c <= 21; $c++) {
      $blocked = [];
      for ($n = 0; $n < 20; $n++) {
        $blocked[] = 'https://forged' . $c . '-' . $n . '.example.test/x.js';
      }
      $this->assertSame(204, $this->post($controller, $signature, '192.0.2.' . $c, $blocked));
    }
    $count = static fn (string $like): int => (int) Query::run($database->select('cppi_violation', 'v')->condition('blocked', $like, 'LIKE')->countQuery())->fetchField();
    $this->assertSame(401, $count('https://forged%'), 'The site allowance, and one reserved kind for the last sender.');

    // Unknown external URLs are stored by origin, so two hosts make two kinds.
    $this->post($controller, $signature, '203.0.113.20', [
      'https://skimmer-a.example.test/a.js',
      'https://skimmer-b.example.test/b.js',
    ]);
    $this->assertSame(1, $count('https://skimmer-%'), "A new sender's first report is stored from the reserve, and only its first.");

    // Every address of one IPv6 network counts as one sender.
    for ($a = 1; $a <= 30; $a++) {
      $this->post($controller, $signature, '2001:db8:1:2::' . dechex($a), ['https://v6-' . $a . '.example.test/x.js']);
    }
    $this->assertSame(1, $count('https://v6-%'), 'A /64 is one sender, so rotating addresses in it buys nothing.');
  }

}
