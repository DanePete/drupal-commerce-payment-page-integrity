<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Policy\Policy;
use Drupal\commerce_payment_page_integrity\Policy\PolicyBuilder;
use Drupal\commerce_payment_page_integrity\Policy\PolicyInputs;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the policies built from the authorized inventory.
 */
#[CoversClass(PolicyBuilder::class)]
#[CoversClass(Policy::class)]
#[CoversClass(PolicyInputs::class)]
#[Group('commerce_payment_page_integrity')]
class PolicyBuilderTest extends UnitTestCase {

  /**
   * A nonce of the length the module generates.
   */
  private const string NONCE = 'AbCdEfGhIjKlMnOpQrStUv';

  /**
   * The full default policy, exactly.
   */
  public function testDefaultPolicy(): void {
    $inputs = new PolicyInputs(
      reportOnly: FALSE,
      nonce: self::NONCE,
      inlineHashes: ['sha384-aaa', 'sha384-bbb'],
      localSources: ['https://shop.example.test/core/misc/'],
      externalSources: ['https://js.example.test/v3/sdk.js'],
      reportUri: 'https://shop.example.test/payment-page-integrity/report/checkout.default.review/sig',
      reportToGroup: 'commerce-payment-page-integrity',
    );
    $policies = (new PolicyBuilder())->build($inputs);
    $this->assertSame('Content-Security-Policy', $policies['primary']->headerName());
    $this->assertSame(
      "script-src 'nonce-AbCdEfGhIjKlMnOpQrStUv' 'strict-dynamic' 'sha384-aaa' 'sha384-bbb' https://shop.example.test/core/misc/ https://js.example.test/v3/sdk.js 'report-sample'; object-src 'none'; base-uri 'self'; report-uri https://shop.example.test/payment-page-integrity/report/checkout.default.review/sig; report-to commerce-payment-page-integrity",
      $policies['primary']->headerValue(),
    );
    $this->assertNotNull($policies['companion']);
    $this->assertSame('Content-Security-Policy-Report-Only', $policies['companion']->headerName());
    $this->assertSame(
      "script-src 'nonce-AbCdEfGhIjKlMnOpQrStUv' 'sha384-aaa' 'sha384-bbb' https://shop.example.test/core/misc/ https://js.example.test/v3/sdk.js 'report-sample'; report-uri https://shop.example.test/payment-page-integrity/report/checkout.default.review/sig; report-to commerce-payment-page-integrity",
      $policies['companion']->headerValue(),
    );
  }

  /**
   * Report-only, allowlist mode, eval and no reporting.
   */
  public function testVariants(): void {
    $builder = new PolicyBuilder();

    $policies = $builder->build(new PolicyInputs(reportOnly: TRUE, nonce: self::NONCE, strictDynamic: FALSE, allowUnsafeEval: TRUE, reportUri: 'https://shop.example.test/r'));
    $this->assertSame('Content-Security-Policy-Report-Only', $policies['primary']->headerName());
    $this->assertSame(["'nonce-" . self::NONCE . "'", "'unsafe-eval'", "'report-sample'"], $policies['primary']->get('script-src'));
    $this->assertNull($policies['companion'], 'Without strict-dynamic the primary policy already lists every source.');
    $this->assertFalse($policies['primary']->has('report-to'));

    $policies = $builder->build(new PolicyInputs(reportOnly: FALSE, nonce: self::NONCE));
    $this->assertFalse($policies['primary']->has('report-uri'), 'A response not sampled for reporting asks for no reports.');
    $this->assertNull($policies['companion'], 'The companion policy only reports, so it is not sent without reporting.');

    $policies = $builder->build(new PolicyInputs(reportOnly: FALSE, nonce: self::NONCE, monitorDescendants: FALSE, reportUri: 'https://shop.example.test/r'));
    $this->assertNull($policies['companion']);
  }

  /**
   * Additional directives are limited to non-script directives.
   */
  public function testAdditionalDirectives(): void {
    $policies = (new PolicyBuilder())->build(new PolicyInputs(reportOnly: FALSE, nonce: self::NONCE, additionalDirectives: [
      'frame-src' => ['https://js.example.test'],
      'connect-src' => ["'self'", 'https://api.example.test'],
      'script-src' => ['*'],
      'script-src-elem' => ["'unsafe-inline'"],
      'img-src' => [],
    ]));
    $directives = $policies['primary']->directives();
    $this->assertSame(['https://js.example.test'], $directives['frame-src']);
    $this->assertSame(["'self'", 'https://api.example.test'], $directives['connect-src']);
    $this->assertNotContains('*', $directives['script-src'], 'Script directives cannot be loosened by configuration.');
    $this->assertArrayNotHasKey('script-src-elem', $directives);
    $this->assertArrayNotHasKey('img-src', $directives);
  }

  /**
   * Source expressions accepted for additional directives.
   *
   * @return array<string, array{string, bool}>
   *   Source and whether it is valid.
   */
  public static function sourceProvider(): array {
    return [
      'self' => ["'self'", TRUE],
      'none' => ["'none'", TRUE],
      'scheme' => ['https:', TRUE],
      'data scheme' => ['data:', TRUE],
      'host' => ['js.example.test', TRUE],
      'host with scheme and path' => ['https://js.example.test/v3/', TRUE],
      'wildcard host' => ['https://*.example.test', TRUE],
      'port' => ['https://js.example.test:8443', TRUE],
      'any port' => ['https://js.example.test:*', TRUE],
      'star' => ['*', TRUE],
      'nonce refused' => ["'nonce-abc'", FALSE],
      'hash refused' => ["'sha256-abc'", FALSE],
      'semicolon injection' => ['https://a.test; script-src *', FALSE],
      'comma' => ['https://a.test,b.test', FALSE],
      'quote in path' => ["https://a.test/'x", FALSE],
      'unknown keyword' => ["'strict-dynamic'", FALSE],
      'empty' => ['', FALSE],
    ];
  }

  /**
   * Tests source validation.
   */
  #[DataProvider('sourceProvider')]
  public function testIsValidSource(string $source, bool $valid): void {
    $this->assertSame($valid, PolicyBuilder::isValidSource($source));
  }

  /**
   * Policy de-duplicates sources and drops empty ones.
   */
  public function testPolicySet(): void {
    $policy = (new Policy(FALSE))->set('img-src', ["'self'", '', "'self'", 'data:']);
    $this->assertSame(["'self'", 'data:'], $policy->get('img-src'));
    $this->assertSame([], $policy->get('font-src'));
    $this->assertSame("img-src 'self' data:", $policy->headerValue());
    $policy->set('upgrade-insecure-requests', []);
    $this->assertSame("img-src 'self' data:; upgrade-insecure-requests", $policy->headerValue());
  }

}
