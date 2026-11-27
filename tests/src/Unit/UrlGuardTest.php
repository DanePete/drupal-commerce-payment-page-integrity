<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Monitor\FetchException;
use Drupal\commerce_payment_page_integrity\Monitor\HostResolver;
use Drupal\commerce_payment_page_integrity\Monitor\UrlGuard;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the SSRF guard on URLs taken from page markup.
 */
#[CoversClass(UrlGuard::class)]
#[Group('commerce_payment_page_integrity')]
class UrlGuardTest extends UnitTestCase {

  /**
   * Addresses and whether they are public.
   *
   * @return array<string, array{string, bool}>
   *   Address and expectation.
   */
  public static function addressProvider(): array {
    return [
      'public v4' => ['93.184.215.14', TRUE],
      'public v6' => ['2606:2800:21f:cb07:6820:80da:af6b:8b2c', TRUE],
      'loopback' => ['127.0.0.1', FALSE],
      'loopback range' => ['127.255.0.9', FALSE],
      'private 10' => ['10.1.2.3', FALSE],
      'private 172' => ['172.20.0.5', FALSE],
      'private 192' => ['192.168.1.1', FALSE],
      'link-local metadata' => ['169.254.169.254', FALSE],
      'carrier-grade NAT' => ['100.64.0.1', FALSE],
      'this network' => ['0.0.0.0', FALSE],
      'documentation' => ['192.0.2.10', FALSE],
      'benchmarking' => ['198.18.0.1', FALSE],
      'multicast' => ['224.0.0.1', FALSE],
      'broadcast' => ['255.255.255.255', FALSE],
      'v6 loopback' => ['::1', FALSE],
      'v6 unspecified' => ['::', FALSE],
      'v6 unique local' => ['fd00::1', FALSE],
      'v6 link-local' => ['fe80::1', FALSE],
      'v4-mapped loopback' => ['::ffff:127.0.0.1', FALSE],
      'v4-mapped public' => ['::ffff:93.184.215.14', TRUE],
      'v4-compatible private' => ['::10.0.0.1', FALSE],
      'NAT64 of private' => ['64:ff9b::a00:1', FALSE],
      '6to4 of loopback' => ['2002:7f00:1::1', FALSE],
      'bracketed' => ['[::1]', FALSE],
      'garbage' => ['not-an-ip', FALSE],
    ];
  }

  /**
   * Tests address classification.
   */
  #[DataProvider('addressProvider')]
  public function testIsPublicAddress(string $address, bool $public): void {
    $this->assertSame($public, UrlGuard::isPublicAddress($address));
  }

  /**
   * URLs that must never be fetched.
   *
   * @return array<string, array{string, list<string>}>
   *   URL and what its host resolves to.
   */
  public static function refusedProvider(): array {
    return [
      'http' => ['http://cdn.example.test/a.js', ['93.184.215.14']],
      'credentials' => ['https://user:pw@cdn.example.test/a.js', ['93.184.215.14']],
      'other port' => ['https://cdn.example.test:8443/a.js', ['93.184.215.14']],
      'internal resolution' => ['https://cdn.example.test/a.js', ['10.0.0.8']],
      'mixed resolution' => ['https://cdn.example.test/a.js', ['93.184.215.14', '127.0.0.1']],
      'does not resolve' => ['https://cdn.example.test/a.js', []],
      'ip literal' => ['https://169.254.169.254/latest/meta-data/', ['169.254.169.254']],
      'v6 literal' => ['https://[::1]/a.js', ['::1']],
      'file' => ['file:///etc/passwd', []],
      'gopher' => ['gopher://cdn.example.test/', ['93.184.215.14']],
    ];
  }

  /**
   * Tests refused URLs.
   *
   * @param string $url
   *   The URL.
   * @param list<string> $addresses
   *   What the host resolves to.
   */
  #[DataProvider('refusedProvider')]
  public function testRefused(string $url, array $addresses): void {
    $resolver = $this->createStub(HostResolver::class);
    $resolver->method('resolve')->willReturn($addresses);
    $this->expectException(FetchException::class);
    (new UrlGuard($resolver))->check($url);
  }

  /**
   * A public https URL is allowed and pinned to the vetted address.
   */
  public function testAllowed(): void {
    $resolver = $this->createMock(HostResolver::class);
    $resolver->expects($this->once())->method('resolve')->with('cdn.example.test')->willReturn(['93.184.215.14']);
    $this->assertSame(['host' => 'cdn.example.test', 'port' => 443, 'ip' => '93.184.215.14'], (new UrlGuard($resolver))->check('https://CDN.example.test/pay/v1/pay.js?x=1'));
  }

}
