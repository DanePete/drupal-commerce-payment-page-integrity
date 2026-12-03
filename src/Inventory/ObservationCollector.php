<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

/**
 * Remembers, for the current request, which script URLs Drupal itself wrote.
 *
 * When the rendered page is inventoried after the response is sent, a script
 * whose URL is in this list is attributed to the library asset it came from,
 * even if a file URL rewrite moved it to another host. Anything else on the
 * page is classified by its URL alone.
 */
class ObservationCollector {

  /**
   * Observed scripts keyed by the absolute URL written into the page.
   *
   * @var array<string, \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript>
   */
  protected array $rendered = [];

  /**
   * Scripts refused before they reached the browser, keyed by inventory key.
   *
   * @var array<string, \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript>
   */
  protected array $refused = [];

  /**
   * Script tags in AJAX markup that the parser could not place.
   */
  protected int $unparsed = 0;

  /**
   * Records a script element Drupal rendered.
   *
   * @param string $url
   *   The src attribute, resolved to an absolute URL.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript $script
   *   What it is.
   */
  public function addRendered(string $url, ObservedScript $script): void {
    $this->rendered[$url] = $script;
  }

  /**
   * Returns what Drupal rendered at a URL, if it did.
   *
   * @param string $url
   *   The src attribute, resolved to an absolute URL.
   */
  public function rendered(string $url): ?ObservedScript {
    return $this->rendered[$url] ?? NULL;
  }

  /**
   * Records a script that was refused server-side.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript $script
   *   The script.
   */
  public function addRefused(ObservedScript $script): void {
    $this->refused[$script->key()] = $script;
  }

  /**
   * Returns the scripts refused server-side during this request.
   *
   * @return list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript>
   *   The scripts.
   */
  public function refused(): array {
    return array_values($this->refused);
  }

  /**
   * Counts script tags in markup that the parser could not place.
   *
   * @param int $count
   *   How many.
   */
  public function addUnparsed(int $count): void {
    $this->unparsed += $count;
  }

  /**
   * Returns how many script tags could not be placed in this request.
   */
  public function unparsed(): int {
    return $this->unparsed;
  }

}
