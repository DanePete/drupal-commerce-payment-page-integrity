<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The authorization state of an inventoried script.
 */
enum ScriptStatus: string {

  // Seen on a payment page, not yet reviewed. Treated as unauthorized.
  case Pending = 'pending';

  // Authorized with a written justification.
  case Authorized = 'authorized';

  // Reviewed and refused. Kept so a reappearance is recognized.
  case Rejected = 'rejected';

  /**
   * Returns a human-readable label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Pending => new TranslatableMarkup('Awaiting review'),
      self::Authorized => new TranslatableMarkup('Authorized'),
      self::Rejected => new TranslatableMarkup('Rejected'),
    };
  }

}
