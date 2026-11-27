<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

use Drupal\Core\Asset\LibraryDependencyResolverInterface;
use Drupal\Core\Asset\LibraryDiscoveryInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Knows which Drupal libraries declare which script files.
 *
 * The inventory is kept per script, because that is what a browser runs and
 * what an assessor examines, but reviewers think in libraries ("this is
 * core/drupal.ajax"), so each item records the libraries that declare it.
 * The same map lets AJAX responses be checked library by library.
 */
class LibraryFileMap {

  /**
   * The reverse map, once loaded: identifier => list of library names.
   *
   * @var array<string, list<string>>|null
   */
  protected ?array $map = NULL;

  /**
   * Constructs a LibraryFileMap.
   *
   * @param \Drupal\Core\Asset\LibraryDiscoveryInterface $libraryDiscovery
   *   The library discovery service.
   * @param \Drupal\Core\Asset\LibraryDependencyResolverInterface $libraryDependencyResolver
   *   The library dependency resolver.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $moduleHandler
   *   The module handler.
   * @param \Drupal\Core\Extension\ThemeHandlerInterface $themeHandler
   *   The theme handler.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend.
   */
  public function __construct(
    protected LibraryDiscoveryInterface $libraryDiscovery,
    protected LibraryDependencyResolverInterface $libraryDependencyResolver,
    protected ModuleHandlerInterface $moduleHandler,
    protected ThemeHandlerInterface $themeHandler,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
  ) {}

  /**
   * Returns the libraries that declare a file path or external URL.
   *
   * @param string $identifier
   *   A root-relative path or an absolute URL.
   *
   * @return list<string>
   *   Library names such as "core/drupal".
   */
  public function librariesFor(string $identifier): array {
    return $this->map()[$identifier] ?? [];
  }

  /**
   * Returns the scripts a set of libraries adds, with their dependencies.
   *
   * @param list<string> $libraries
   *   Library names.
   * @param list<string> $already_loaded
   *   Libraries the page already has, which are not added again.
   *
   * @return array<string, list<array{type: string, data: string}>>
   *   For each requested library, the JS assets it would add.
   */
  public function scriptsFor(array $libraries, array $already_loaded = []): array {
    $loaded = $this->libraryDependencyResolver->getLibrariesWithDependencies($already_loaded);
    $result = [];
    foreach ($libraries as $library) {
      $result[$library] = [];
      $closure = array_diff($this->libraryDependencyResolver->getLibrariesWithDependencies([$library]), $loaded);
      foreach ($closure as $name) {
        if (!str_contains($name, '/')) {
          continue;
        }
        [$extension, $short_name] = explode('/', $name, 2);
        $definition = $this->libraryDiscovery->getLibraryByName($extension, $short_name);
        if (!is_array($definition)) {
          continue;
        }
        foreach ($definition['js'] ?? [] as $asset) {
          if (isset($asset['data'], $asset['type']) && in_array($asset['type'], ['file', 'external'], TRUE)) {
            $result[$library][] = ['type' => (string) $asset['type'], 'data' => (string) $asset['data']];
          }
        }
      }
    }
    return $result;
  }

  /**
   * Builds or loads the reverse map.
   *
   * @return array<string, list<string>>
   *   Identifier => library names.
   */
  protected function map(): array {
    if ($this->map !== NULL) {
      return $this->map;
    }
    $cid = 'commerce_payment_page_integrity:library_file_map';
    $cached = $this->cache->get($cid);
    if ($cached && is_array($cached->data)) {
      return $this->map = $cached->data;
    }
    $map = [];
    $extensions = array_merge(['core'], array_keys($this->moduleHandler->getModuleList()), array_keys($this->themeHandler->listInfo()));
    foreach ($extensions as $extension) {
      try {
        $libraries = $this->libraryDiscovery->getLibrariesByExtension($extension);
      }
      catch (\Exception) {
        // A broken library definition elsewhere must not break payment pages.
        continue;
      }
      foreach ($libraries as $name => $definition) {
        foreach ($definition['js'] ?? [] as $asset) {
          if (isset($asset['data']) && is_string($asset['data'])) {
            $map[$asset['data']][] = $extension . '/' . $name;
          }
        }
      }
    }
    $this->cache->set($cid, $map, CacheBackendInterface::CACHE_PERMANENT, ['library_info', 'config:core.extension']);
    return $this->map = $map;
  }

}
