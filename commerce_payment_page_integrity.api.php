<?php

/**
 * @file
 * Developer API of Commerce Payment Page Integrity.
 *
 * The module invokes no hooks of its own. Integration points:
 *
 * - The commerce_payment_page_integrity.alert_raised event
 *   (\Drupal\commerce_payment_page_integrity\Event\AlertRaisedEvent) fires
 *   once per new alert, after it is stored, logged and emailed. Subscribe to
 *   forward alerts to a SIEM, chat channel or paging service.
 * - The services, autowirable by class name, are documented in README.md:
 *   SensitivePageResolver (which pages are payment pages), ScriptInventory
 *   (record, authorize, list), IntegrityCheck (run the check), AlertManager
 *   and EvidenceExporter.
 * - Services tagged commerce_payment_page_integrity.sensitive_page_provider
 *   (implementing SensitivePageProviderInterface) add pages of their own.
 * - When the Content-Security-Policy module is installed, the payment page
 *   policy is applied in its csp.policy_alter event at priority -1024; a
 *   subscriber that must see the final payment page policy runs below that.
 */

declare(strict_types=1);

use Drupal\commerce_payment_page_integrity\Event\AlertRaisedEvent;

/**
 * Example subscriber method: forwards critical alerts to an on-call service.
 *
 * Register a class with this method as an event_subscriber service and
 * return [AlertRaisedEvent::NAME => 'onAlert'] from getSubscribedEvents().
 *
 * @param \Drupal\commerce_payment_page_integrity\Event\AlertRaisedEvent $event
 *   The event.
 */
function example_payment_page_alert_subscriber(AlertRaisedEvent $event): void {
  if ($event->severity->value !== 'critical') {
    return;
  }
  \Drupal::httpClient()->post('https://oncall.example.test/hooks/payments', [
    'json' => [
      'alert' => $event->alertId,
      'type' => $event->type,
      // The summary can quote untrusted values; the receiver must escape it.
      'summary' => $event->summary,
    ],
    'timeout' => 5,
  ]);
}
