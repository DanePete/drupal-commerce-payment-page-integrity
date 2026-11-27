<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Unit;

use Drupal\commerce_payment_page_integrity\Inventory\Integrity;
use Drupal\commerce_payment_page_integrity\Inventory\LocalScriptHasher;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that page-supplied paths cannot read files outside the Drupal root.
 */
#[CoversClass(LocalScriptHasher::class)]
#[Group('commerce_payment_page_integrity')]
class LocalScriptHasherTest extends UnitTestCase {

  /**
   * A made-up Drupal root with a file outside it.
   */
  protected string $base;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->base = sys_get_temp_dir() . '/cppi-hasher-' . bin2hex(random_bytes(6));
    mkdir($this->base . '/root/core/misc', 0777, TRUE);
    file_put_contents($this->base . '/root/core/misc/drupal.js', 'var a = 1;');
    file_put_contents($this->base . '/root/core/misc/notes.txt', 'not a script');
    file_put_contents($this->base . '/outside.js', 'var secret = 1;');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach (['/root/core/misc/drupal.js', '/root/core/misc/notes.txt', '/outside.js'] as $file) {
      @unlink($this->base . $file);
    }
    @rmdir($this->base . '/root/core/misc');
    @rmdir($this->base . '/root/core');
    @rmdir($this->base . '/root');
    @rmdir($this->base);
    parent::tearDown();
  }

  /**
   * Paths that climb out of the root, or are not scripts.
   *
   * @return array<string, array{string}>
   *   Paths.
   */
  public static function refusedProvider(): array {
    return [
      'parent directory' => ['../outside.js'],
      'parent inside a path' => ['core/misc/../../../outside.js'],
      'leading slash and parent' => ['/../outside.js'],
      'dot segment' => ['core/./misc/drupal.js'],
      'backslash' => ['core\\misc\\drupal.js'],
      'null byte' => ["core/misc/drupal.js\0.js"],
      'not a script' => ['core/misc/notes.txt'],
      'directory' => ['core/misc'],
      'missing file' => ['core/misc/missing.js'],
      'empty' => [''],
    ];
  }

  /**
   * Refused paths hash to NULL.
   */
  #[DataProvider('refusedProvider')]
  public function testRefused(string $path): void {
    $hasher = new LocalScriptHasher($this->base . '/root', new MemoryBackend($this->createStub(TimeInterface::class)));
    $this->assertNull($hasher->hash($path));
  }

  /**
   * A file in the root is hashed; the cache key includes the inode change time.
   *
   * Someone who alters a file can keep its size and set its modification time
   * back, but cannot set back its inode change time.
   */
  public function testHashAndCacheKey(): void {
    $time = $this->createStub(TimeInterface::class);
    $time->method('getRequestTime')->willReturn(1000);
    $time->method('getCurrentTime')->willReturn(1000);
    $cache = new MemoryBackend($time);
    $hasher = new LocalScriptHasher($this->base . '/root', $cache);
    $this->assertSame(Integrity::hash('var a = 1;'), $hasher->hash('/core/misc/drupal.js'));

    $path = 'core/misc/drupal.js';
    $stat = stat($this->base . '/root/' . $path);
    $this->assertIsArray($stat);
    $cid = 'commerce_payment_page_integrity:file_hash:' . hash('sha256', $path);
    $signature = static fn (int $ctime): string => implode(':', [
      $stat['size'],
      $stat['mtime'],
      $ctime,
      $stat['ino'],
      $stat['dev'],
    ]);

    // An entry with the file's exact signature is trusted, which shows the
    // cache is really consulted.
    $cache->set($cid, ['signature' => $signature($stat['ctime']), 'hash' => 'sha384-cached']);
    $hasher->reset();
    $this->assertSame('sha384-cached', $hasher->hash($path));

    // The same size and modification time with another inode change time is
    // a different file version.
    $cache->set($cid, ['signature' => $signature($stat['ctime'] - 1), 'hash' => 'sha384-cached']);
    $hasher->reset();
    $this->assertSame(Integrity::hash('var a = 1;'), $hasher->hash($path));
  }

}
