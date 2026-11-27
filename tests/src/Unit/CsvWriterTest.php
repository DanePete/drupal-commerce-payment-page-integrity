<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Export\CsvWriter;
use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests spreadsheet-safe CSV and the hash format.
 */
#[CoversClass(CsvWriter::class)]
#[CoversClass(Integrity::class)]
#[Group('commerce_payment_page_integrity')]
class CsvWriterTest extends UnitTestCase {

  /**
   * Formula-like cells are neutralized; everything else is untouched.
   */
  public function testCells(): void {
    $this->assertSame("'=HYPERLINK(\"https://evil.example.test\")", CsvWriter::cell('=HYPERLINK("https://evil.example.test")'));
    $this->assertSame("'+1+1", CsvWriter::cell('+1+1'));
    $this->assertSame("'@SUM(A1)", CsvWriter::cell('@SUM(A1)'));
    $this->assertSame("'-2+3", CsvWriter::cell('-2+3'));
    $this->assertSame("'\tx", CsvWriter::cell("\tx"));
    $this->assertSame('-5', CsvWriter::cell('-5'), 'Negative numbers stay numbers.');
    $this->assertSame('42', CsvWriter::cell(42));
    $this->assertSame('yes', CsvWriter::cell(TRUE));
    $this->assertSame('no', CsvWriter::cell(FALSE));
    $this->assertSame('', CsvWriter::cell(NULL));
    $this->assertSame('core/misc/drupal.js', CsvWriter::cell('core/misc/drupal.js'));
    // Cells a semicolon-separated locale would split.
    $this->assertSame("x;'=HYPERLINK(\"https://evil.example.test\")", CsvWriter::cell('x;=HYPERLINK("https://evil.example.test")'));
    $this->assertSame("a; '+1", CsvWriter::cell('a; +1'));
    $this->assertSame("line\n'@SUM(A1)", CsvWriter::cell("line\n@SUM(A1)"));
    $this->assertSame('sha384-abc', CsvWriter::cell('sha384-abc'));
  }

  /**
   * Rows are written as RFC 4180 CSV.
   */
  public function testWriteRow(): void {
    $handle = fopen('php://memory', 'r+');
    $this->assertIsResource($handle);
    CsvWriter::writeRow($handle, ['a,b', 'say "hi"', '=1', NULL, 3]);
    rewind($handle);
    $this->assertSame("\"a,b\",\"say \"\"hi\"\"\",'=1,,3\n", stream_get_contents($handle));
  }

  /**
   * Hashes are SHA-384 in the SRI format.
   */
  public function testIntegrity(): void {
    $this->assertSame('sha384-HT2E9NfWiuQ/w1PRai+hTyqW16NIoCGA/m8VQDUopfAtcz6YQjtsMmQd5uRbVDpW', Integrity::hash('alert(1)'));
    $this->assertTrue(Integrity::isValid(Integrity::hash('x')));
    $this->assertTrue(Integrity::isValid('sha256-' . base64_encode(hash('sha256', 'x', TRUE))));
    $this->assertFalse(Integrity::isValid('sha1-abc'));
    $this->assertFalse(Integrity::isValid('sha384-short'));
    $this->assertFalse(Integrity::isValid("sha384-" . str_repeat('A', 64) . "' 'unsafe-inline"));
  }

}
