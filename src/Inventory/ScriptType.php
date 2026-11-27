<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The kinds of payment page script the inventory tracks.
 */
enum ScriptType: string {

  // A file served from this site, identified by its path from the web root.
  case File = 'file';

  // A script loaded from another origin, identified by its URL.
  case External = 'external';

  // An inline script element, identified by the hash of its content, which is
  // also the CSP hash-source that authorizes it.
  case Inline = 'inline';

  /**
   * Returns a human-readable label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::File => new TranslatableMarkup('Local file'),
      self::External => new TranslatableMarkup('External'),
      self::Inline => new TranslatableMarkup('Inline'),
    };
  }

}
