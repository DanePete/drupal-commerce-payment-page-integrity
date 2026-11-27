<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

/**
 * Decides whether the scheduled check may fetch a URL taken from a page.
 *
 * External script URLs come from rendered page markup, which an attacker who
 * can inject a script tag also controls. Fetching them must never let that
 * attacker make this server request internal addresses (cloud metadata
 * services, the database host, the admin interface of a router), so only
 * https to globally routable addresses is allowed, and the connection is
 * pinned to the address that was checked, which defeats DNS rebinding.
 *
 * The storefront base URL is the one exception: an administrator configured
 * it explicitly, and it is often an internal address.
 */
class UrlGuard {

  /**
   * Constructs a UrlGuard.
   *
   * @param \Drupal\commerce_payment_page_integrity\Monitor\HostResolver $resolver
   *   The host resolver.
   */
  public function __construct(
    protected HostResolver $resolver,
  ) {}

  /**
   * Checks an external URL and returns the address to connect to.
   *
   * @param string $url
   *   The absolute URL.
   *
   * @return array{host: string, port: int, ip: string}
   *   The host, port and the vetted IP address to pin the connection to.
   *
   * @throws \Drupal\commerce_payment_page_integrity\Monitor\FetchException
   *   When the URL may not be fetched.
   */
  public function check(string $url): array {
    $parts = parse_url($url);
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
      throw new FetchException('Only https URLs are fetched.');
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
      throw new FetchException('URLs with credentials are not fetched.');
    }
    $host = strtolower(trim($parts['host'], '[]'));
    $port = (int) ($parts['port'] ?? 443);
    if ($port !== 443) {
      throw new FetchException('Only the standard https port is fetched.');
    }
    $addresses = $this->resolver->resolve($host);
    if (!$addresses) {
      throw new FetchException('The host does not resolve.');
    }
    foreach ($addresses as $address) {
      if (!self::isPublicAddress($address)) {
        // Refuse the host outright if any of its addresses is internal; a
        // name that mixes both is a rebinding attempt or a misconfiguration.
        throw new FetchException('The host resolves to a non-public address.');
      }
    }
    return ['host' => $host, 'port' => $port, 'ip' => $addresses[0]];
  }

  /**
   * Whether an IP address is globally routable.
   *
   * Rejects private, loopback, link-local, carrier-grade NAT, documentation,
   * benchmarking, multicast and reserved ranges, IPv4-mapped and translated
   * IPv6 forms of those, and unique-local and site-local IPv6.
   *
   * @param string $address
   *   An IPv4 or IPv6 address.
   */
  public static function isPublicAddress(string $address): bool {
    $address = trim($address, '[]');
    if (filter_var($address, FILTER_VALIDATE_IP) === FALSE) {
      return FALSE;
    }
    // IPv6 forms that embed an IPv4 address are judged by that address.
    $packed = inet_pton($address);
    if ($packed !== FALSE && strlen($packed) === 16) {
      $prefix = substr($packed, 0, 12);
      // IPv4-mapped (::ffff:0:0/96), IPv4-compatible (::/96, deprecated but
      // still routed by some stacks) and NAT64 (64:ff9b::/96).
      if ($prefix === str_repeat("\0", 10) . "\xff\xff" || $prefix === str_repeat("\0", 12) || $prefix === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
        $ipv4 = inet_ntop(substr($packed, 12));
        return $ipv4 !== FALSE && self::isPublicAddress($ipv4);
      }
      // 6to4 carries the IPv4 address in bytes 2 to 5.
      if (substr($packed, 0, 2) === "\x20\x02") {
        $ipv4 = inet_ntop(substr($packed, 2, 4));
        return $ipv4 !== FALSE && self::isPublicAddress($ipv4);
      }
    }
    // Multicast is not in RFC 6890's registry, so it is refused separately:
    // 224.0.0.0/4 and ff00::/8.
    if ($packed !== FALSE && ((strlen($packed) === 4 && (ord($packed[0]) & 0xF0) === 0xE0) || (strlen($packed) === 16 && $packed[0] === "\xff"))) {
      return FALSE;
    }
    // FILTER_FLAG_GLOBAL_RANGE (PHP 8.2+) applies RFC 6890's "global" column,
    // which covers the other ranges listed above.
    return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== FALSE;
  }

}
