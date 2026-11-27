<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

/**
 * Resolves host names to IP addresses.
 *
 * A service of its own so that tests can resolve made-up hosts without DNS.
 */
class HostResolver {

  /**
   * Returns every IPv4 and IPv6 address of a host.
   *
   * @param string $host
   *   A host name or an IP literal (IPv6 without brackets).
   *
   * @return list<string>
   *   The addresses; empty when the name does not resolve.
   */
  public function resolve(string $host): array {
    if (filter_var($host, FILTER_VALIDATE_IP)) {
      return [$host];
    }
    $records = @dns_get_record($host, DNS_A | DNS_AAAA);
    $addresses = [];
    foreach ($records ?: [] as $record) {
      if (isset($record['ip'])) {
        $addresses[] = (string) $record['ip'];
      }
      elseif (isset($record['ipv6'])) {
        $addresses[] = (string) $record['ipv6'];
      }
    }
    if (!$addresses) {
      // dns_get_record() skips /etc/hosts; fall back to the system resolver.
      $fallback = gethostbynamel($host);
      $addresses = $fallback ?: [];
    }
    return array_values(array_unique($addresses));
  }

}
