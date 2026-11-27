<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Report\InvalidReportException;
use Drupal\commerce_payment_page_integrity\Report\ViolationReport;
use Drupal\commerce_payment_page_integrity\Report\ViolationReportParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests parsing of untrusted violation reports.
 */
#[CoversClass(ViolationReportParser::class)]
#[CoversClass(ViolationReport::class)]
#[Group('commerce_payment_page_integrity')]
class ViolationReportParserTest extends UnitTestCase {

  /**
   * The parser.
   */
  protected ViolationReportParser $parser;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->parser = new ViolationReportParser();
  }

  /**
   * A legacy report-uri body, as Firefox and older browsers send it.
   */
  public function testLegacyFormat(): void {
    $body = json_encode([
      'csp-report' => [
        'document-uri' => 'https://shop.example.test/checkout/12/review?coupon=SAVE',
        'referrer' => 'https://shop.example.test/cart',
        'violated-directive' => 'script-src-elem',
        'effective-directive' => 'script-src-elem',
        'original-policy' => "script-src 'nonce-abc'",
        'disposition' => 'enforce',
        'blocked-uri' => 'https://evil.example.test/skim.js?c=4111111111111111',
        'line-number' => 12,
        'column-number' => '40',
        'source-file' => 'https://shop.example.test/core/misc/drupal.js?v=11',
        'status-code' => 200,
        'script-sample' => 'var c="4111 1111 1111 1111";',
      ],
    ]);
    $result = $this->parser->parse((string) $body, 'application/csp-report', 'shop.example.test');
    $this->assertSame(0, $result['skipped']);
    $this->assertCount(1, $result['reports']);
    $report = $result['reports'][0];
    $this->assertSame('script-src-elem', $report->directive);
    $this->assertSame('https://evil.example.test/skim.js', $report->blocked, 'The query string, which carries stolen data, is dropped.');
    $this->assertSame('https://shop.example.test/core/misc/drupal.js', $report->sourceFile);
    $this->assertSame(12, $report->line);
    $this->assertSame(40, $report->column);
    $this->assertSame('enforce', $report->disposition);
    $this->assertSame('var c="[number removed]";', $report->sample);
    $this->assertSame('/checkout/12/review', $report->documentPath);
  }

  /**
   * A Reporting API batch, as Chromium sends it.
   */
  public function testReportingApiFormat(): void {
    $body = json_encode([
      [
        'type' => 'csp-violation',
        'url' => 'https://shop.example.test/checkout/12/review',
        'age' => 10,
        'user_agent' => 'Mozilla/5.0',
        'body' => [
          'documentURL' => 'https://shop.example.test/checkout/12/review',
          'blockedURL' => 'inline',
          'effectiveDirective' => 'script-src-elem',
          'disposition' => 'report',
          'sample' => 'alert(1)',
          'lineNumber' => 3,
        ],
      ],
      ['type' => 'deprecation', 'url' => 'https://shop.example.test/', 'body' => ['id' => 'x']],
      [
        'type' => 'csp-violation',
        'url' => 'https://other.example.test/',
        'body' => [
          'documentURL' => 'https://other.example.test/',
          'blockedURL' => 'eval',
          'effectiveDirective' => 'script-src',
        ],
      ],
    ]);
    $result = $this->parser->parse((string) $body, 'application/reports+json', 'shop.example.test');
    $this->assertCount(1, $result['reports']);
    $this->assertSame(2, $result['skipped'], 'Other report types and other hosts are skipped.');
    $this->assertSame('inline', $result['reports'][0]->blocked);
    $this->assertSame('report', $result['reports'][0]->disposition);
    $this->assertSame('alert(1)', $result['reports'][0]->sample);
  }

  /**
   * Hostile and malformed bodies.
   *
   * @return array<string, array{string, string, int}>
   *   Body, content type and expected status.
   */
  public static function invalidProvider(): array {
    return [
      'media type' => ['{}', 'text/plain', 415],
      'form post' => ['a=b', 'application/x-www-form-urlencoded', 415],
      'not json' => ['{"csp-report":', 'application/csp-report', 400],
      'scalar' => ['"hello"', 'application/json', 400],
      'object without report' => ['{"x":1}', 'application/csp-report', 400],
      'too deep' => [str_repeat('[', 50) . str_repeat(']', 50), 'application/reports+json', 400],
    ];
  }

  /**
   * Tests refusal of invalid bodies.
   */
  #[DataProvider('invalidProvider')]
  public function testInvalid(string $body, string $content_type, int $status): void {
    try {
      $this->parser->parse($body, $content_type, 'shop.example.test');
      $this->fail('The body was accepted.');
    }
    catch (InvalidReportException $e) {
      $this->assertSame($status, $e->getCode());
    }
  }

  /**
   * Field validation and bounds.
   */
  public function testFieldValidation(): void {
    $make = static fn (array $fields): string => (string) json_encode(['csp-report' => $fields + ['document-uri' => 'https://shop.example.test/checkout/1/review']]);

    $result = $this->parser->parse($make(['effective-directive' => 'script-src; drop table', 'blocked-uri' => 'inline']), 'application/csp-report; charset=utf-8', 'shop.example.test');
    $this->assertSame([], $result['reports'], 'A directive that is not a directive name is refused.');

    $result = $this->parser->parse($make([
      'violated-directive' => 'script-src-attr \'nonce-x\'',
      'blocked-uri' => '',
      'line-number' => -5,
      'column-number' => 99999999999,
      'disposition' => 'bogus',
    ]), 'application/csp-report', 'SHOP.example.test');
    $report = $result['reports'][0];
    $this->assertSame('script-src-attr', $report->directive, 'The directive is taken from violated-directive when needed.');
    $this->assertSame('unknown', $report->blocked);
    $this->assertSame(0, $report->line);
    $this->assertSame(10000000, $report->column);
    $this->assertSame('enforce', $report->disposition);

    $result = $this->parser->parse($make(['effective-directive' => 'script-src', 'document-uri' => 'not a url']), 'application/csp-report', 'shop.example.test');
    $this->assertSame(1, $result['skipped']);
  }

  /**
   * No more than MAX_REPORTS entries are read from one body.
   */
  public function testBatchCap(): void {
    $report = [
      'type' => 'csp-violation',
      'url' => 'https://shop.example.test/x',
      'body' => ['effectiveDirective' => 'script-src', 'blockedURL' => 'eval'],
    ];
    $body = json_encode(array_fill(0, 500, $report));
    $result = $this->parser->parse((string) $body, 'application/reports+json', 'shop.example.test');
    $this->assertCount(ViolationReportParser::MAX_REPORTS, $result['reports']);
  }

  /**
   * Identical reports share an aggregate key; different ones do not.
   */
  public function testAggregateKey(): void {
    $a = new ViolationReport('script-src-elem', 'inline', '', 1, 1, 'enforce', 'x', '/a');
    $b = new ViolationReport('script-src-elem', 'inline', '', 9, 9, 'enforce', 'x', '/b');
    $c = new ViolationReport('script-src-elem', 'inline', '', 1, 1, 'report', 'x', '/a');
    $this->assertSame($a->aggregateKey('p'), $b->aggregateKey('p'), 'Line, column and document path do not split a kind.');
    $this->assertNotSame($a->aggregateKey('p'), $c->aggregateKey('p'));
    $this->assertNotSame($a->aggregateKey('p'), $a->aggregateKey('q'));
  }

}
