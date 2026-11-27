<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

/**
 * The scripts found in one payment page document.
 */
final class ExtractionResult {

  /**
   * Constructs an ExtractionResult.
   *
   * @param list<\Drupal\commerce_payment_page_integrity\Inventory\ObservedScript> $scripts
   *   The executable scripts, in document order, without duplicates.
   * @param int $inlineHandlers
   *   How many inline event handler attributes and javascript: links the
   *   document contains.
   */
  public function __construct(
    public readonly array $scripts,
    public readonly int $inlineHandlers,
  ) {}

}
