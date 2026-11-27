<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Export;

/**
 * Writes CSV that is safe to open in a spreadsheet.
 *
 * Evidence exports contain values that came from page markup and browser
 * reports. A cell starting with "=", "+", "-", "@" or a control character is
 * evaluated as a formula by spreadsheet software, so such cells are prefixed
 * with an apostrophe (OWASP CSV injection guidance).
 */
final class CsvWriter {

  /**
   * Writes one row.
   *
   * @param resource $handle
   *   An open, writable stream.
   * @param list<scalar|null> $row
   *   The cells.
   */
  public static function writeRow($handle, array $row): void {
    fputcsv($handle, array_map([self::class, 'cell'], $row), ',', '"', '');
  }

  /**
   * Makes one cell safe.
   *
   * @param scalar|null $value
   *   The value.
   */
  public static function cell(mixed $value): string {
    if ($value === NULL) {
      return '';
    }
    if (is_bool($value)) {
      return $value ? 'yes' : 'no';
    }
    $value = (string) $value;
    // A spreadsheet in a locale that separates fields with semicolons (or
    // one that splits on tabs or new lines) starts a new cell inside this
    // one, so a trigger character after any such separator is neutralized
    // too, not only at the start.
    $value = (string) preg_replace('/([;,|\t\r\n]\s*)([=+\-@])/', "$1'$2", $value);
    if ($value !== '' && (str_contains("=+-@\t\r", $value[0]) && !is_numeric($value))) {
      return "'" . $value;
    }
    return $value;
  }

}
