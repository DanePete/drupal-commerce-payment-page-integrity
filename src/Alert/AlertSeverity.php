<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Alert;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How urgent an alert is.
 */
enum AlertSeverity: string {

  // Protection or monitoring is not working: the policy is missing from a
  // payment page, or the scheduled check could not run.
  case Critical = 'critical';

  // A possible indicator of compromise: an unauthorized or changed script, a
  // changed security header, a new kind of policy violation.
  case Warning = 'warning';

  // Worth recording but expected in normal operation, such as scripts found
  // while the first inventory is still being reviewed.
  case Notice = 'notice';

  /**
   * Returns a human-readable label.
   *
   * @param array{langcode?: string|null} $options
   *   Translation options, for example the language of an email.
   */
  public function label(array $options = []): TranslatableMarkup {
    return match ($this) {
      self::Critical => new TranslatableMarkup('Critical', [], $options),
      self::Warning => new TranslatableMarkup('Warning', [], $options),
      self::Notice => new TranslatableMarkup('Notice', [], $options),
    };
  }

  /**
   * Returns the matching log level.
   */
  public function logLevel(): int {
    return match ($this) {
      self::Critical => RfcLogLevel::CRITICAL,
      self::Warning => RfcLogLevel::WARNING,
      self::Notice => RfcLogLevel::NOTICE,
    };
  }

  /**
   * Returns a number that orders severities, higher is more urgent.
   */
  public function rank(): int {
    return match ($this) {
      self::Critical => 3,
      self::Warning => 2,
      self::Notice => 1,
    };
  }

}
