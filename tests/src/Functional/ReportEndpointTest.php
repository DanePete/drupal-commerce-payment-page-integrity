<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Functional;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\commerce_payment_page_integrity\Policy\ReportEndpoint;
use Drupal\commerce_payment_page_integrity\Report\ViolationRecorder;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests the hardening of the unauthenticated violation report endpoint.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class ReportEndpointTest extends BrowserTestBase {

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
   * Posts a body to the report endpoint.
   *
   * @param string $body
   *   The body.
   * @param string $content_type
   *   The content type.
   * @param string|null $url
   *   The URL, or NULL for the signed URL of the review step.
   * @param array<string, string> $headers
   *   Extra headers.
   */
  protected function post(string $body, string $content_type = 'application/csp-report', ?string $url = NULL, array $headers = []): ResponseInterface {
    $url ??= $this->container->get(ReportEndpoint::class)->url('checkout.default.review');
    return $this->getHttpClient()->request('POST', $url, [
      'body' => $body,
      'headers' => ['Content-Type' => $content_type] + $headers,
      'http_errors' => FALSE,
    ]);
  }

  /**
   * Builds a legacy report about this site.
   *
   * @param string $blocked
   *   The blocked URL.
   */
  protected function report(string $blocked): string {
    return (string) json_encode([
      'csp-report' => [
        'document-uri' => $this->baseUrl . '/checkout/1/review?coupon=FREE',
        'effective-directive' => 'script-src-elem',
        'blocked-uri' => $blocked,
        'disposition' => 'enforce',
        'script-sample' => '',
      ],
    ]);
  }

  /**
   * Every hostile request is refused cheaply; valid ones are stored safely.
   */
  public function testHardening(): void {
    $host = (string) parse_url($this->baseUrl, PHP_URL_HOST);
    $recorder = $this->container->get(ViolationRecorder::class);

    // A valid report, carrying stolen data in the blocked URL.
    $response = $this->post($this->report('https://evil.example.test/collect?cc=4111111111111111&exp=12/29'));
    $this->assertSame(204, $response->getStatusCode());
    $this->assertSame('', (string) $response->getBody());
    $this->assertSame([], $response->getHeader('Set-Cookie'), 'No session is started.');
    $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
    $rows = $recorder->list([], NULL);
    $this->assertCount(1, $rows);
    $this->assertSame('https://evil.example.test/…', $rows[0]['blocked'], 'A URL nobody authorized is kept as its origin: its path and query can carry anything.');
    // The path as the browser had it, under the site's base path if any.
    $this->assertSame(rtrim((string) parse_url($this->baseUrl, PHP_URL_PATH), '/') . '/checkout/1/review', $rows[0]['document_path']);
    $everything = json_encode(Query::run(\Drupal::database()->select('cppi_violation', 'v')->fields('v'))->fetchAll()) . json_encode(Query::run(\Drupal::database()->select('cppi_alert', 'a')->fields('a'))->fetchAll());
    $this->assertStringNotContainsString('4111', (string) $everything, 'The card number is stored nowhere.');

    // A Reporting API batch.
    $batch = json_encode([[
      'type' => 'csp-violation',
      'url' => $this->baseUrl . '/checkout/1/review',
      'body' => [
        'documentURL' => $this->baseUrl . '/checkout/1/review',
        'blockedURL' => 'inline',
        'effectiveDirective' => 'script-src-elem',
        'disposition' => 'report',
        'sample' => 'steal()',
      ],
    ],
    ]);
    $this->assertSame(204, $this->post((string) $batch, 'application/reports+json')->getStatusCode());
    $this->assertCount(2, $recorder->list([], NULL));

    // A report about another site is accepted and ignored.
    $other = str_replace($host, 'elsewhere.example.test', $this->report('https://evil.example.test/a.js'));
    $this->assertSame(204, $this->post($other)->getStatusCode());
    $this->assertCount(2, $recorder->list([], NULL));

    $endpoint = $this->container->get(ReportEndpoint::class);
    $good = $endpoint->url('checkout.default.review');
    $this->assertSame(404, $this->post($this->report('x'), 'application/csp-report', substr($good, 0, -4) . 'AAAA')->getStatusCode(), 'A bad signature.');
    $this->assertSame(404, $this->post($this->report('x'), 'application/csp-report', $endpoint->url('checkout.unknown.review'))->getStatusCode(), 'A signed but unknown page.');
    $this->assertSame(415, $this->post($this->report('x'), 'text/plain')->getStatusCode());
    $this->assertSame(400, $this->post('{"csp-report": [', 'application/csp-report')->getStatusCode());
    $this->assertSame(400, $this->post('', 'application/csp-report')->getStatusCode());
    $this->assertSame(413, $this->post(str_repeat(' ', 70000) . '{}', 'application/csp-report')->getStatusCode());
    $this->assertSame(405, $this->getHttpClient()->request('GET', $good, ['http_errors' => FALSE])->getStatusCode());
  }

  /**
   * Per-client rate limiting.
   */
  public function testRateLimit(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('reporting.client_limit', 3)->save();
    $statuses = [];
    for ($i = 0; $i < 5; $i++) {
      $response = $this->post($this->report('https://evil' . $i . '.example.test/x.js'));
      $statuses[] = $response->getStatusCode();
    }
    $this->assertSame([204, 204, 204, 429, 429], $statuses);
    $this->assertSame('60', $this->post($this->report('x'))->getHeaderLine('Retry-After'));
    $this->assertCount(3, $this->container->get(ViolationRecorder::class)->list([], NULL));

    // The global limit protects the site from many clients at once.
    $this->config('commerce_payment_page_integrity.settings')->set('reporting.client_limit', 100)->set('reporting.global_limit', 1)->save();
    \Drupal::flood()->clear('commerce_payment_page_integrity.report_global', 'all');
    $this->assertSame(204, $this->post($this->report('https://evil.example.test/g1.js'))->getStatusCode());
    $this->assertSame(429, $this->post($this->report('https://evil.example.test/g2.js'))->getStatusCode());
  }

}
