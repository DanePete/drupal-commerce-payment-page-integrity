<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\EventSubscriber;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\ConfigInstallerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Records every change to the settings, and alerts when one weakens them.
 *
 * PCI DSS 11.6.1 expects that anti-skimming measures cannot be removed from
 * payment pages without a prompt alert. The settings can remove them: a page
 * excluded, monitoring off, the policy loosened. Whatever saves them (the
 * form, a configuration import, a deployment, code), the change is written
 * to the history with a before-and-after of each key, and a weakening raises
 * a critical alert, which is emailed at once.
 */
class SettingsChangeSubscriber implements EventSubscriberInterface {

  /**
   * The settings object.
   */
  public const string CONFIG = 'commerce_payment_page_integrity.settings';

  /**
   * The order of the modes, from least to most protective.
   */
  protected const array MODES = ['inventory' => 0, 'report_only' => 1, 'enforce' => 2];

  /**
   * Constructs a SettingsChangeSubscriber.
   *
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   * @param \Drupal\Core\Config\ConfigInstallerInterface $configInstaller
   *   The config installer, which knows whether an import is running.
   */
  public function __construct(
    protected EventLog $eventLog,
    protected AlertManager $alertManager,
    protected AccountProxyInterface $currentUser,
    protected ConfigInstallerInterface $configInstaller,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => ['onSave', 0]];
  }

  /**
   * Records a settings save.
   *
   * @param \Drupal\Core\Config\ConfigCrudEvent $event
   *   The event.
   */
  public function onSave(ConfigCrudEvent $event): void {
    $config = $event->getConfig();
    if ($config->getName() !== self::CONFIG) {
      return;
    }
    $before = $config->getOriginal();
    // The first save is the module's own installation.
    if (!is_array($before) || $before === []) {
      return;
    }
    $changes = self::diff(self::flatten($before), self::flatten($config->getRawData()));
    if (!$changes) {
      return;
    }
    $weakened = array_keys(array_filter(
      $changes,
      static fn (array $change, string $key): bool => self::weakens($key, $change['before'], $change['after']),
      ARRAY_FILTER_USE_BOTH,
    ));
    $via = $this->configInstaller->isSyncing() ? 'configuration import' : (PHP_SAPI === 'cli' ? 'command line' : 'settings form');
    $who = $this->currentUser->isAuthenticated() ? $this->currentUser->getAccountName() : $via;
    $keys = implode(', ', array_keys($changes));
    $message = new TranslatableMarkup('The settings were changed (@via): @keys.', ['@via' => $via, '@keys' => $keys]);
    $this->eventLog->log('settings_changed', $message, [
      'uid' => (int) $this->currentUser->id(),
      'data' => [
        'changes' => $changes,
        'weakened' => $weakened,
        'via' => $via,
        'account_name' => $this->currentUser->getAccountName(),
      ],
    ]);
    if ($weakened) {
      $this->alertManager->raise('settings_weakened', hash('sha256', (string) json_encode($changes) . microtime()), AlertSeverity::Critical,
        new TranslatableMarkup('Payment page protection was weakened in the settings by @who: @keys. If nobody meant to, restore them and find out who changed them.', [
          '@who' => $who,
          '@keys' => implode(', ', $weakened),
        ]),
        ['changes' => array_intersect_key($changes, array_flip($weakened)), 'via' => $via]);
    }
    else {
      $this->alertManager->raise('settings_changed', hash('sha256', (string) json_encode($changes) . microtime()), AlertSeverity::Notice,
        new TranslatableMarkup('The payment page integrity settings were changed by @who: @keys.', [
          '@who' => $who,
          '@keys' => $keys,
        ]),
        ['changes' => $changes, 'via' => $via]);
    }
  }

  /**
   * Whether a change of one setting makes the protection weaker.
   *
   * @param string $key
   *   The dotted key.
   * @param mixed $before
   *   The old value.
   * @param mixed $after
   *   The new value.
   */
  public static function weakens(string $key, mixed $before, mixed $after): bool {
    $removed = static fn (): bool => is_array($before) && array_diff(self::scalars($before), self::scalars(is_array($after) ? $after : [])) !== [];
    $added = static fn (): bool => is_array($after) && array_diff(self::scalars($after), self::scalars(is_array($before) ? $before : [])) !== [];
    return match ($key) {
      'mode' => (self::MODES[(string) $after] ?? 0) < (self::MODES[(string) $before] ?? 0),
      'monitor.enabled', 'policy.strict_dynamic', 'policy.monitor_descendants', 'policy.local_sri', 'inventory.observe_live_traffic', 'reporting.reporting_api', 'commerce.detect_payment_panes' => (bool) $before && !$after,
      'policy.allow_unsafe_eval' => !$before && (bool) $after,
      'policy.changed_script_action' => $after === 'allow',
      'policy.additional_directives' => $added() || $removed(),
      'pages.excluded' => $added(),
      'pages.routes', 'commerce.checkout_steps', 'commerce.payment_panes', 'monitor.headers', 'alerts.emails' => $removed(),
      'monitor.interval' => (int) $after > (int) $before,
      'reporting.sample_percent', 'reporting.retention_days', 'alerts.retention_days' => (int) $after < (int) $before,
      'alerts.email_min_severity' => (AlertSeverity::tryFrom((string) $after)?->rank() ?? 0) > (AlertSeverity::tryFrom((string) $before)?->rank() ?? 0),
      default => FALSE,
    };
  }

  /**
   * Flattens settings to dotted keys, keeping lists whole.
   *
   * @param array<string, mixed> $data
   *   The settings.
   * @param string $prefix
   *   The key prefix.
   *
   * @return array<string, mixed>
   *   Values by dotted key.
   */
  protected static function flatten(array $data, string $prefix = ''): array {
    $flat = [];
    foreach ($data as $key => $value) {
      $name = $prefix . $key;
      if (is_array($value) && $value !== [] && !array_is_list($value)) {
        $flat += self::flatten($value, $name . '.');
      }
      else {
        $flat[$name] = $value;
      }
    }
    return $flat;
  }

  /**
   * Returns the keys whose values differ.
   *
   * @param array<string, mixed> $before
   *   Old values by key.
   * @param array<string, mixed> $after
   *   New values by key.
   *
   * @return array<string, array{before: mixed, after: mixed}>
   *   The changes.
   */
  protected static function diff(array $before, array $after): array {
    $changes = [];
    foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
      if (str_starts_with($key, '_core')) {
        continue;
      }
      $old = $before[$key] ?? NULL;
      $new = $after[$key] ?? NULL;
      if ($old != $new) {
        $changes[$key] = ['before' => $old, 'after' => $new];
      }
    }
    return $changes;
  }

  /**
   * Turns a list into comparable strings.
   *
   * @param array<mixed> $values
   *   The list.
   *
   * @return list<string>
   *   The values as strings.
   */
  protected static function scalars(array $values): array {
    return array_values(array_map(static fn ($value): string => is_scalar($value) ? (string) $value : (string) json_encode($value), $values));
  }

}
