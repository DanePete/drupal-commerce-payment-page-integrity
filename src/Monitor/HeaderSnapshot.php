<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

/**
 * Normalizes and compares the security-impacting headers of a payment page.
 *
 * PCI DSS 11.6.1 asks for alerts on unauthorized changes to the
 * "security-impacting HTTP headers" of payment pages as received. Values that
 * legitimately differ on every response are normalized first: CSP nonces are
 * masked, and cookies are reduced to their name and attributes (their values
 * are session secrets and must never be stored).
 */
final class HeaderSnapshot {

  /**
   * Reduces response headers to the monitored, normalized set.
   *
   * @param array<string, list<string>> $headers
   *   Response headers, names lowercased.
   * @param list<string> $monitored
   *   The header names to keep, lowercased.
   *
   * @return array<string, list<string>>
   *   Normalized values keyed by header name, both sorted.
   */
  public static function normalize(array $headers, array $monitored): array {
    $snapshot = [];
    foreach ($monitored as $name) {
      $name = strtolower(trim($name));
      if ($name === '' || empty($headers[$name])) {
        continue;
      }
      $values = [];
      foreach ($headers[$name] as $value) {
        $value = trim((string) preg_replace('/\s+/', ' ', $value));
        $values[] = match ($name) {
          'content-security-policy', 'content-security-policy-report-only' => (string) preg_replace("/'nonce-[^']*'/", "'nonce-*'", $value),
          'set-cookie' => self::cookie($value),
          default => $value,
        };
      }
      sort($values);
      $snapshot[$name] = $values;
    }
    ksort($snapshot);
    return $snapshot;
  }

  /**
   * Lists the differences between a baseline and a current snapshot.
   *
   * @param array<string, list<string>> $baseline
   *   The accepted snapshot.
   * @param array<string, list<string>> $current
   *   The snapshot just taken.
   *
   * @return list<array{header: string, change: string, before: list<string>, after: list<string>}>
   *   One entry per header that was added, removed or changed.
   */
  public static function diff(array $baseline, array $current): array {
    $changes = [];
    $names = array_unique(array_merge(array_keys($baseline), array_keys($current)));
    sort($names);
    foreach ($names as $name) {
      $before = $baseline[$name] ?? [];
      $after = $current[$name] ?? [];
      if ($before === $after) {
        continue;
      }
      $changes[] = [
        'header' => $name,
        'change' => !$before ? 'added' : (!$after ? 'removed' : 'changed'),
        'before' => $before,
        'after' => $after,
      ];
    }
    return $changes;
  }

  /**
   * Reduces a Set-Cookie value to its name and security attributes.
   *
   * @param string $value
   *   The header value.
   */
  private static function cookie(string $value): string {
    $parts = array_map('trim', explode(';', $value));
    $name = trim(explode('=', (string) array_shift($parts), 2)[0]);
    $attributes = [];
    foreach ($parts as $part) {
      [$attribute, $attribute_value] = array_pad(explode('=', $part, 2), 2, NULL);
      $attribute = strtolower(trim((string) $attribute));
      if ($attribute === '' || in_array($attribute, ['expires', 'max-age'], TRUE)) {
        // Lifetimes move with the clock; they are not a security change.
        continue;
      }
      $attributes[] = $attribute_value === NULL ? $attribute : $attribute . '=' . strtolower(trim($attribute_value));
    }
    sort($attributes);
    return implode('; ', array_merge([$name], $attributes));
  }

  /**
   * Replaces nonces in a policy with a placeholder.
   *
   * @param string $value
   *   A Content-Security-Policy value.
   */
  public static function maskNonces(string $value): string {
    return (string) preg_replace("/'nonce-[^']*'/", "'nonce-*'", trim((string) preg_replace('/\s+/', ' ', $value)));
  }

  /**
   * Returns the script directives of a policy, normalized for comparison.
   *
   * @param string $value
   *   A Content-Security-Policy value, nonces masked.
   *
   * @return array<string, list<string>>
   *   Sources by directive name, both sorted.
   */
  public static function scriptDirectives(string $value): array {
    $directives = [];
    foreach (explode(';', $value) as $directive) {
      $tokens = preg_split('/\s+/', trim($directive)) ?: [];
      $name = strtolower((string) array_shift($tokens));
      // A browser obeys the first directive of a name and ignores repeats
      // (CSP3 section 2.2.1), so a repeat must not stand in for it here.
      if (in_array($name, ['script-src', 'script-src-elem', 'script-src-attr'], TRUE) && !isset($directives[$name])) {
        sort($tokens);
        $directives[$name] = $tokens;
      }
    }
    ksort($directives);
    return $directives;
  }

  /**
   * Replaces the script directives of a policy with a placeholder.
   *
   * @param string $value
   *   A Content-Security-Policy value.
   */
  public static function withoutScriptDirectives(string $value): string {
    $parts = [];
    foreach (explode(';', $value) as $directive) {
      $directive = trim($directive);
      $name = strtolower((string) strtok($directive, " \t"));
      $parts[] = in_array($name, ['script-src', 'script-src-elem', 'script-src-attr'], TRUE) ? $name . ' (as built from the inventory)' : $directive;
    }
    return implode('; ', array_filter($parts, static fn (string $part): bool => $part !== ''));
  }

  /**
   * Removes the reporting directives of a policy.
   *
   * @param string $value
   *   A Content-Security-Policy value.
   */
  public static function withoutReportDirectives(string $value): string {
    $parts = [];
    foreach (explode(';', $value) as $directive) {
      $directive = trim($directive);
      if (!in_array(strtolower((string) strtok($directive, " \t")), ['report-uri', 'report-to'], TRUE)) {
        $parts[] = $directive;
      }
    }
    return implode('; ', array_filter($parts, static fn (string $part): bool => $part !== ''));
  }

}
