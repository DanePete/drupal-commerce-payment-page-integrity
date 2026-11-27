<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

/**
 * Computes content hashes in the Subresource Integrity format.
 *
 * SHA-384 is what the SRI specification recommends, and the same string works
 * as a CSP hash-source for inline scripts, so one hash identifies a script
 * everywhere: in the inventory, in integrity attributes and in the policy.
 */
final class Integrity {

  /**
   * The algorithm prefix used for every hash.
   */
  public const string ALGORITHM = 'sha384';

  /**
   * Returns the SRI hash of some bytes, for example "sha384-oqVu...".
   *
   * @param string $content
   *   The exact bytes delivered to the browser.
   */
  public static function hash(string $content): string {
    return self::ALGORITHM . '-' . base64_encode(hash(self::ALGORITHM, $content, TRUE));
  }

  /**
   * Checks that a string is a well-formed SRI hash this module produces.
   *
   * @param string $value
   *   The candidate hash.
   */
  public static function isValid(string $value): bool {
    return (bool) preg_match('/^sha(256|384|512)-[A-Za-z0-9+\/]{43,88}={0,2}$/', $value);
  }

}
