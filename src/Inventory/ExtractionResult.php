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
   * @param int $unparsedScripts
   *   How many scripts a browser builds from the markup that the parser did
   *   not build alike (same type, sources and content). The HTML5 parser
   *   used here differs from browsers in places, such as noscript, which
   *   browsers read as raw text, so each one is a script that may run and
   *   that nobody can see as it will run.
   */
  public function __construct(
    public readonly array $scripts,
    public readonly int $inlineHandlers,
    public readonly int $unparsedScripts = 0,
  ) {}

}
