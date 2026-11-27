<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;

/**
 * Guards the boundary between the engine and the Commerce integration.
 *
 * Everything that knows about Drupal Commerce must live in src/Commerce, so
 * that the inventory, policy and change detection engine can serve pages that
 * have nothing to do with payments, and could become a package of its own.
 */
#[CoversNothing]
#[Group('commerce_payment_page_integrity')]
class EngineIndependenceTest extends UnitTestCase {

  /**
   * No engine file refers to a Commerce namespace.
   */
  public function testEngineDoesNotUseCommerce(): void {
    $root = dirname(__DIR__, 3) . '/src';
    $offenders = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
        continue;
      }
      $relative = substr($file->getPathname(), strlen($root) + 1);
      if (str_starts_with($relative, 'Commerce/')) {
        continue;
      }
      $code = (string) file_get_contents($file->getPathname());
      if (preg_match_all('/\\\\?Drupal\\\\commerce(?!_payment_page_integrity\\\\(?!Commerce\\\\))[a-z_]*\\\\/', $code, $matches)) {
        $offenders[$relative] = array_values(array_unique($matches[0]));
      }
    }
    $this->assertSame([], $offenders, 'Engine classes must not depend on Commerce; move the code into src/Commerce behind SensitivePageProviderInterface.');
  }

}
