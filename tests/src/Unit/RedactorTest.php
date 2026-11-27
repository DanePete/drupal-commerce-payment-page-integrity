<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Privacy\Redactor;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that card numbers and personal data never reach storage.
 */
#[CoversClass(Redactor::class)]
#[Group('commerce_payment_page_integrity')]
class RedactorTest extends UnitTestCase {

  /**
   * Text redaction cases.
   *
   * @return array<string, array{string, string}>
   *   Input and expected output.
   */
  public static function textProvider(): array {
    return [
      'plain card number' => ['card=4111111111111111&cvc=1', 'card=[number removed]&cvc=1'],
      'spaced card number' => ['4111 1111 1111 1111', '[number removed]'],
      'dashed 15 digits' => ['3782-822463-10005', '[number removed]'],
      'dotted 13 digits' => ['4222.2222.22222', '[number removed]'],
      '19 digits' => ['6011000990139424123', '[number removed]'],
      'twelve digits pass' => ['order 123456789012', 'order 123456789012'],
      'line numbers pass' => ['line 42 col 7', 'line 42 col 7'],
      'email' => ['send to jane.doe+shop@example.test now', 'send to [email removed] now'],
      'control characters' => ["a\x00b\x07c\x1Bd", 'abcd'],
      'newlines kept' => ["a\nb", "a\nb"],
      'slash separated' => ['/4111/1111/1111/1111', '/[number removed]'],
      'underscore separated' => ['4111_1111_1111_1111', '[number removed]'],
      'base64 in a path' => ['/c/NDExMTExMTExMTExMTExMQ==', '[encoded number removed]'],
      'base64url' => ['q=eyJuIjoiNDExMTExMTExMTExMTExMSJ9', 'q=[encoded number removed]'],
      'hex' => ['/x/34313131313131313131313131313131', '[encoded number removed]'],
      'percent-encoded' => ['%34%31%31%31%31%31%31%31%31%31%31%31%31%31%31%31', '[encoded number removed]'],
      'file paths pass' => [
        '/modules/contrib/commerce_payment_provider/js/checkout.form.js',
        '/modules/contrib/commerce_payment_provider/js/checkout.form.js',
      ],
      'hashes pass' => [
        'sha384-a0NTU0D9ADFbRJlHpr8ybM7699mZJ0KPaJQRO7eT0QXSap2vVOxxCOf4DACJZZKf',
        'sha384-a0NTU0D9ADFbRJlHpr8ybM7699mZJ0KPaJQRO7eT0QXSap2vVOxxCOf4DACJZZKf',
      ],
    ];
  }

  /**
   * Tests text redaction.
   */
  #[DataProvider('textProvider')]
  public function testText(string $input, string $expected): void {
    $this->assertSame($expected, Redactor::text($input, 200));
  }

  /**
   * Tests truncation and invalid UTF-8.
   */
  public function testTruncationAndEncoding(): void {
    $this->assertSame('abcd…', Redactor::text('abcdefghij', 5));
    $this->assertSame(5, mb_strlen(Redactor::text(str_repeat('é', 50), 5)));
    $result = Redactor::text("ok\xC3\x28bad", 50);
    $this->assertTrue(mb_check_encoding($result, 'UTF-8'));
    $this->assertStringStartsWith('ok', $result);
  }

  /**
   * URL reduction cases.
   *
   * @return array<string, array{string, string|null}>
   *   Input and expected output.
   */
  public static function urlProvider(): array {
    return [
      'query and fragment dropped' => [
        'https://evil.example.test/collect?cc=4111111111111111#x',
        'https://evil.example.test/collect',
      ],
      'credentials dropped' => ['https://user:secret@cdn.example.test/a.js', 'https://cdn.example.test/a.js'],
      'port kept' => ['https://cdn.example.test:8443/a.js', 'https://cdn.example.test:8443/a.js'],
      'host lowercased' => ['HTTPS://CDN.Example.TEST/A.js', 'https://cdn.example.test/A.js'],
      'card number in path' => [
        'https://evil.example.test/c/4111111111111111/x.gif',
        'https://evil.example.test/c/[number removed]/x.gif',
      ],
      'data url' => ['data:text/javascript,alert(1)', 'data'],
      'blob url' => ['blob:https://shop.example.test/1234', 'blob'],
      'extension' => ['chrome-extension://abcdefghijklmnop/inject.js', 'chrome-extension'],
      'other scheme' => ['ftp://files.example.test/a.js', 'ftp'],
      'not a url' => ['inline', NULL],
      'empty' => ['', NULL],
      'bad host' => ['https://bad host.example.test/', NULL],
    ];
  }

  /**
   * Tests URL reduction.
   */
  #[DataProvider('urlProvider')]
  public function testUrl(string $input, ?string $expected): void {
    $this->assertSame($expected, Redactor::url($input));
  }

  /**
   * Long URLs are capped.
   */
  public function testUrlLength(): void {
    $url = Redactor::url('https://cdn.example.test/' . str_repeat('a', 2000));
    $this->assertNotNull($url);
    $this->assertSame(512, mb_strlen($url));
    $this->assertNull(Redactor::url('https://cdn.example.test/' . str_repeat('a', 9000)));
  }

  /**
   * Browser extension noise is recognized.
   */
  public function testBrowserNoise(): void {
    $this->assertTrue(Redactor::isBrowserNoise('moz-extension'));
    $this->assertTrue(Redactor::isBrowserNoise('safari-web-extension'));
    $this->assertFalse(Redactor::isBrowserNoise('https://evil.example.test/x.js'));
    $this->assertFalse(Redactor::isBrowserNoise('inline'));
  }

}
