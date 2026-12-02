<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Monitor\HeaderSnapshot;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests normalizing and comparing security headers.
 */
#[CoversClass(HeaderSnapshot::class)]
#[Group('commerce_payment_page_integrity')]
class HeaderSnapshotTest extends UnitTestCase {

  /**
   * Nonces, cookie values and lifetimes never cause a difference.
   */
  public function testNormalization(): void {
    $monitored = ['content-security-policy', 'set-cookie', 'x-frame-options', 'strict-transport-security'];
    $first = HeaderSnapshot::normalize([
      'content-security-policy' => ["script-src  'nonce-AAAAAAAAAAAAAAAAAAAAAA' 'strict-dynamic'"],
      'set-cookie' => ['SESSabc=secret-session-id; expires=Wed, 26 Nov 2026 10:00:00 GMT; Max-Age=3600; path=/; secure; HttpOnly; SameSite=Lax'],
      'x-frame-options' => ['SAMEORIGIN'],
      'content-type' => ['text/html'],
    ], $monitored);
    $second = HeaderSnapshot::normalize([
      'x-frame-options' => ['SAMEORIGIN'],
      'set-cookie' => ['SESSabc=another-id; Path=/; Secure; HttpOnly; SameSite=lax; Expires=Thu, 27 Nov 2026 10:00:00 GMT'],
      'content-security-policy' => ["script-src 'nonce-BBBBBBBBBBBBBBBBBBBBBB' 'strict-dynamic'"],
    ], $monitored);
    $this->assertSame($first, $second);
    $this->assertSame([
      'content-security-policy' => ["script-src 'nonce-*' 'strict-dynamic'"],
      'set-cookie' => ['SESSabc; httponly; path=/; samesite=lax; secure'],
      'x-frame-options' => ['SAMEORIGIN'],
    ], $first);
    $this->assertStringNotContainsString('secret', json_encode($first) ?: '', 'Cookie values are never kept.');
  }

  /**
   * Added, removed and changed headers are reported.
   */
  public function testDiff(): void {
    $baseline = [
      'content-security-policy' => ["script-src 'nonce-*'"],
      'strict-transport-security' => ['max-age=31536000'],
      'x-frame-options' => ['DENY'],
    ];
    $current = [
      'content-security-policy' => ["script-src 'nonce-*' https://evil.example.test"],
      'x-frame-options' => ['DENY'],
      'access-control-allow-origin' => ['*'],
    ];
    $diff = HeaderSnapshot::diff($baseline, $current);
    $this->assertSame([
      ['header' => 'access-control-allow-origin', 'change' => 'added', 'before' => [], 'after' => ['*']],
      [
        'header' => 'content-security-policy',
        'change' => 'changed',
        'before' => ["script-src 'nonce-*'"],
        'after' => ["script-src 'nonce-*' https://evil.example.test"],
      ],
      ['header' => 'strict-transport-security', 'change' => 'removed', 'before' => ['max-age=31536000'], 'after' => []],
    ], $diff);
    $this->assertSame([], HeaderSnapshot::diff($baseline, $baseline));
  }

  /**
   * Several values of one header are compared as a set.
   */
  public function testMultipleValues(): void {
    $a = HeaderSnapshot::normalize(['content-security-policy-report-only' => ['b', 'a']], ['content-security-policy-report-only']);
    $b = HeaderSnapshot::normalize(['content-security-policy-report-only' => ['a', 'b']], ['content-security-policy-report-only']);
    $this->assertSame($a, $b);
  }

  /**
   * The module's own script directives are compared as sets, not as text.
   *
   * The policy changes with every authorization; the header baseline must not.
   */
  public function testScriptDirectives(): void {
    $received = "script-src 'nonce-x' 'strict-dynamic' https://b.example.test/ https://a.example.test/; object-src 'none'; script-src-elem 'nonce-x'";
    $this->assertSame([
      'script-src' => ["'nonce-x'", "'strict-dynamic'", 'https://a.example.test/', 'https://b.example.test/'],
      'script-src-elem' => ["'nonce-x'"],
    ], HeaderSnapshot::scriptDirectives($received));
    $this->assertSame("script-src (as built from the inventory); object-src 'none'; script-src-elem (as built from the inventory)", HeaderSnapshot::withoutScriptDirectives($received));
    $this->assertSame(
      HeaderSnapshot::withoutScriptDirectives("script-src 'nonce-x' https://a.example.test/; object-src 'none'"),
      HeaderSnapshot::withoutScriptDirectives("script-src 'nonce-x' https://a.example.test/ https://c.example.test/; object-src 'none'"),
      'Authorizing a script does not change the baseline.',
    );
    $this->assertNotSame(
      HeaderSnapshot::withoutScriptDirectives("script-src 'nonce-x'; object-src 'none'"),
      HeaderSnapshot::withoutScriptDirectives("script-src 'nonce-x'; object-src *"),
      'Every other directive still counts.',
    );
    // A browser obeys the first of two directives with the same name and
    // ignores the rest, so the first is the one compared: a loose script-src
    // put in front of the module's own must not pass as the module's.
    $this->assertSame([
      'script-src' => ["'unsafe-inline'", 'https:'],
    ], HeaderSnapshot::scriptDirectives("Script-Src https: 'unsafe-inline'; script-src 'nonce-x' 'strict-dynamic'; object-src 'none'"));
  }

  /**
   * The report address depends on where the check runs; the rest does not.
   */
  public function testReportDirectives(): void {
    $this->assertSame(
      "script-src 'nonce-x'; object-src 'none'",
      HeaderSnapshot::withoutReportDirectives("script-src 'nonce-x'; report-uri https://shop.example.test/shop/payment-page-integrity/report/x/y; object-src 'none'; report-to commerce-payment-page-integrity"),
    );
    $this->assertSame(
      HeaderSnapshot::withoutReportDirectives("object-src 'none'; report-uri http://default/payment-page-integrity/report/x/y"),
      HeaderSnapshot::withoutReportDirectives("object-src 'none'; report-uri https://shop.example.test/shop/payment-page-integrity/report/x/y"),
    );
  }

}
