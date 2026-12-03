<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Page\SensitivePage;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Utility\Error;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Inventories payment pages from real customer views, after the response.
 *
 * The page is parsed once the response has been sent (kernel.terminate), so
 * customers never wait for it, and at most once per page per configured
 * interval, so a busy checkout does not write on every view. What customers
 * actually receive (other payment methods, other roles, content blocks) can
 * differ from what the scheduled check sees; this catches the difference.
 */
class ObservationRecorder {

  /**
   * Work queued during the request.
   *
   * @var list<array{page: \Drupal\commerce_payment_page_integrity\Page\SensitivePage, html?: string, urls?: list<string>, document_url: string, site_base: string}>
   */
  protected array $queue = [];

  /**
   * Constructs an ObservationRecorder.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptExtractor $extractor
   *   The script extractor.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservationCollector $collector
   *   The observation collector.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\LocalScriptHasher $hasher
   *   The local file hasher.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend, used for the per-page throttle.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   */
  public function __construct(
    protected ScriptExtractor $extractor,
    protected ScriptInventory $inventory,
    protected ObservationCollector $collector,
    protected LocalScriptHasher $hasher,
    protected AlertManager $alertManager,
    protected ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'cache.default')]
    protected CacheBackendInterface $cache,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.commerce_payment_page_integrity')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Claims the observation slot of a page, if live observation is due.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param string $kind
   *   Either "document" or "ajax".
   */
  public function claim(SensitivePage $page, string $kind): bool {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    if (!$settings->get('inventory.observe_live_traffic')) {
      return FALSE;
    }
    $interval = (int) $settings->get('inventory.observe_interval');
    if ($interval <= 0) {
      return TRUE;
    }
    $cid = 'commerce_payment_page_integrity:observed:' . $kind . ':' . $page->id;
    if ($this->cache->get($cid)) {
      return FALSE;
    }
    $this->cache->set($cid, TRUE, $this->time->getCurrentTime() + $interval);
    return TRUE;
  }

  /**
   * Queues a rendered document for inventory.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param string $html
   *   The document as sent.
   * @param string $document_url
   *   The absolute document URL.
   * @param string $site_base
   *   The absolute site base URL with base path and trailing slash.
   */
  public function queueDocument(SensitivePage $page, string $html, string $document_url, string $site_base): void {
    $this->queue[] = ['page' => $page, 'html' => $html, 'document_url' => $document_url, 'site_base' => $site_base];
  }

  /**
   * Queues the script URLs an AJAX response adds.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param list<string> $urls
   *   The src values from the add_js commands.
   * @param string $document_url
   *   The absolute request URL.
   * @param string $site_base
   *   The absolute site base URL with base path and trailing slash.
   * @param list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript> $scripts
   *   Scripts without a URL that the response's markup carries: inline ones
   *   and data: URLs, which Drupal's AJAX code runs as well.
   */
  public function queueAjax(SensitivePage $page, array $urls, string $document_url, string $site_base, array $scripts = []): void {
    $this->queue[] = [
      'page' => $page,
      'urls' => $urls,
      'scripts' => $scripts,
      'document_url' => $document_url,
      'site_base' => $site_base,
    ];
  }

  /**
   * Records queued observations and scripts refused during the request.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage|null $page
   *   The page of the request, for refused scripts.
   */
  public function flush(?SensitivePage $page): void {
    try {
      $refused = $this->collector->refused();
      if ($page !== NULL && $refused) {
        $this->inventory->recordObservation($page, $refused, 'ajax');
        foreach ($refused as $script) {
          $this->alertManager->raise('refused_script', $script->key(), AlertSeverity::Warning,
            new TranslatableMarkup('Unauthorized script @script was withheld from an AJAX response on @page.', [
              '@script' => $script->identifier,
              '@page' => $page->label,
            ]),
            ['identifier' => $script->identifier, 'type' => $script->type->value], $page->id);
        }
      }
      if ($page !== NULL && $this->collector->unparsed() > 0) {
        $this->raiseUnparsed($page, $this->collector->unparsed(), 'ajax');
      }
      foreach ($this->queue as $item) {
        if (isset($item['html'])) {
          $extraction = $this->extractor->extract($item['html'], $item['document_url'], $item['site_base']);
          $scripts = $extraction->scripts;
          if ($extraction->unparsedScripts > 0) {
            $this->raiseUnparsed($item['page'], $extraction->unparsedScripts, 'live');
          }
        }
        else {
          $scripts = array_merge($this->fromUrls($item['urls'] ?? [], $item['document_url'], $item['site_base']), $item['scripts'] ?? []);
        }
        $this->inventory->recordObservation($item['page'], $this->withLocalHashes($scripts), isset($item['html']) ? 'live' : 'ajax');
      }
    }
    catch (\Throwable $e) {
      // Inventory runs after the customer has their page; a failure here must
      // never surface to them, but it must not be silent either.
      Error::logException($this->logger, $e);
    }
    $this->queue = [];
  }

  /**
   * Raises the alert about script tags the parser could not place.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePage $page
   *   The page.
   * @param int $count
   *   How many.
   * @param string $source
   *   Where they were seen: "live" or "ajax".
   */
  protected function raiseUnparsed(SensitivePage $page, int $count, string $source): void {
    $this->alertManager->raise('unparsed_script', $page->id, AlertSeverity::Warning,
      new TranslatableMarkup('@page holds @count script tags that a browser may run but the inventory cannot read, written the way skimmers hide from tools (inside noscript, SVG or odd comments). Inspect the page source.', [
        '@page' => $page->label,
        '@count' => $count,
      ]),
      ['count' => $count, 'source' => $source], $page->id);
  }

  /**
   * Builds observed scripts from script URLs.
   *
   * @param list<string> $urls
   *   The URLs.
   * @param string $document_url
   *   The base for relative URLs.
   * @param string $site_base
   *   The site base URL.
   *
   * @return list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript>
   *   The scripts.
   */
  protected function fromUrls(array $urls, string $document_url, string $site_base): array {
    $scripts = [];
    foreach ($urls as $url) {
      $script = $this->extractor->fromSource($url, $document_url, $site_base) ?? ScriptExtractor::fromDataUrl($url);
      if ($script !== NULL) {
        $scripts[] = $script;
      }
    }
    return $scripts;
  }

  /**
   * Attributes rendered scripts to their asset and hashes local files.
   *
   * @param list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript> $scripts
   *   The scripts as found in the markup.
   *
   * @return list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript>
   *   The scripts with identifiers and hashes resolved.
   */
  protected function withLocalHashes(array $scripts): array {
    $result = [];
    foreach ($scripts as $script) {
      if ($script->url !== NULL && ($rendered = $this->collector->rendered($script->url))) {
        $script = $rendered;
      }
      if ($script->type === ScriptType::File && $script->hash === NULL) {
        $script = $script->withHash($this->hasher->hash($script->identifier));
      }
      $result[] = $script;
    }
    return $result;
  }

}
