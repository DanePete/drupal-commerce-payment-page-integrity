<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Event;

use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched once when a new alert is raised (not for repeats of it).
 *
 * Subscribe to forward alerts to a SIEM, a chat channel or a paging service.
 * The alert is already stored, logged and, within the email limits, emailed
 * when this fires. Values in the summary and details can quote browser
 * reports and page markup: treat them as untrusted text.
 */
final class AlertRaisedEvent extends Event {

  /**
   * The event name.
   */
  public const string NAME = 'commerce_payment_page_integrity.alert_raised';

  /**
   * Constructs an AlertRaisedEvent.
   *
   * @param int $alertId
   *   The alert ID.
   * @param string $type
   *   The alert type, for example "script_changed".
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertSeverity $severity
   *   The severity.
   * @param string $summary
   *   The one-line summary.
   * @param array<string, mixed> $details
   *   Structured details.
   * @param string|null $pageId
   *   The payment page concerned, if any.
   * @param int|null $scriptId
   *   The inventory item concerned, if any.
   */
  public function __construct(
    public readonly int $alertId,
    public readonly string $type,
    public readonly AlertSeverity $severity,
    public readonly string $summary,
    public readonly array $details,
    public readonly ?string $pageId,
    public readonly ?int $scriptId,
  ) {}

}
