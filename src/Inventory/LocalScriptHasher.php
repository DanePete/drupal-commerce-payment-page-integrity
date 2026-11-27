<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

use Drupal\Core\Cache\CacheBackendInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hashes local script files as they are on disk.
 *
 * Payment pages render each script separately (see PaymentPageAssetResolver),
 * so every script element maps to one file whose hash can be compared with
 * the authorized version and written into its integrity attribute. Hashes are
 * cached against the file's size and modification time, so a page view costs
 * a stat() per script, not a read.
 */
class LocalScriptHasher {

  /**
   * Files larger than this are not hashed.
   */
  private const int MAX_BYTES = 8388608;

  /**
   * Hashes computed during this request, keyed by path.
   *
   * @var array<string, string|null>
   */
  protected array $hashes = [];

  /**
   * Constructs a LocalScriptHasher.
   *
   * @param string $appRoot
   *   The Drupal root.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend.
   */
  public function __construct(
    #[Autowire(param: 'app.root')]
    protected string $appRoot,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
  ) {}

  /**
   * Returns the SRI hash of a file, or NULL when it is not a readable file.
   *
   * @param string $path
   *   The path relative to the Drupal root, as used in library definitions.
   */
  public function hash(string $path): ?string {
    if (array_key_exists($path, $this->hashes)) {
      return $this->hashes[$path];
    }
    $this->hashes[$path] = NULL;
    $file = $this->resolve($path);
    if ($file === NULL) {
      return NULL;
    }
    clearstatcache(TRUE, $file);
    $stat = @stat($file);
    if ($stat === FALSE || $stat['size'] > self::MAX_BYTES) {
      return NULL;
    }
    // The inode change time is part of the key: someone who modifies a file
    // can set its modification time back (touch -r), but not its ctime.
    $signature = implode(':', [$stat['size'], $stat['mtime'], $stat['ctime'], $stat['ino'], $stat['dev']]);
    $cid = 'commerce_payment_page_integrity:file_hash:' . hash('sha256', $path);
    $cached = $this->cache->get($cid);
    if ($cached && is_array($cached->data) && ($cached->data['signature'] ?? NULL) === $signature) {
      return $this->hashes[$path] = (string) $cached->data['hash'];
    }
    $content = @file_get_contents($file);
    if ($content === FALSE) {
      return NULL;
    }
    $hash = Integrity::hash($content);
    $this->cache->set($cid, ['signature' => $signature, 'hash' => $hash], CacheBackendInterface::CACHE_PERMANENT, ['commerce_payment_page_integrity:file_hashes']);
    return $this->hashes[$path] = $hash;
  }

  /**
   * Maps a root-relative path to a file inside the Drupal root.
   *
   * @param string $path
   *   The relative path.
   *
   * @return string|null
   *   The absolute file path, or NULL when the path escapes the root or is
   *   not a regular file.
   */
  protected function resolve(string $path): ?string {
    $path = ltrim($path, '/');
    // Paths can come from page markup, so refuse anything that could climb
    // out of the root. Symlinks the site owner placed in the root (a module
    // checked out elsewhere, for example) are followed deliberately. Only
    // JavaScript files are read from disk; other script URLs are hashed over
    // HTTP by the scheduled check.
    if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\') || preg_match('#(^|/)\.\.?(/|$)#', $path) || !preg_match('/\.m?js$/i', $path)) {
      return NULL;
    }
    $file = $this->appRoot . '/' . $path;
    return is_file($file) ? $file : NULL;
  }

  /**
   * Forgets hashes computed during this request.
   */
  public function reset(): void {
    $this->hashes = [];
  }

}
