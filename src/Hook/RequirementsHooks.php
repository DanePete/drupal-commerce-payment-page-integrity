<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Hook;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Status report entries, so misconfiguration shows where admins look.
 */
class RequirementsHooks {

  use StringTranslationTrait;

  /**
   * Constructs RequirementsHooks.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The sensitive page resolver.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected DateFormatterInterface $dateFormatter,
    protected ScriptInventory $inventory,
    protected AlertManager $alertManager,
    protected SensitivePageResolver $pageResolver,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   *
   * @return array<string, array<string, mixed>>
   *   Requirements.
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $overview = Url::fromRoute('commerce_payment_page_integrity.overview')->toString();
    $settings_url = Url::fromRoute('commerce_payment_page_integrity.settings')->toString();
    $requirements = [];

    $mode = (string) $settings->get('mode');
    $requirements['commerce_payment_page_integrity_policy'] = [
      'title' => $this->t('Payment page policy'),
      'value' => match ($mode) {
        'enforce' => $this->t('Enforced'),
        'report_only' => $this->t('Report-only'),
        default => $this->t('Not sent (inventory only)'),
      },
      'description' => match ($mode) {
        'enforce' => $this->t('Browsers refuse payment page scripts that are not authorized.'),
        'report_only' => $this->t('Unauthorized payment page scripts still run; they are only reported. <a href=":url">Enforce the policy</a> once reports are clean.', [':url' => $settings_url]),
        default => $this->t('No Content-Security-Policy is sent on payment pages yet. <a href=":url">Review the inventory</a>, then switch to report-only.', [':url' => $overview]),
      },
      'severity' => $mode === 'enforce' ? RequirementSeverity::OK : RequirementSeverity::Warning,
    ];

    $requirements['commerce_payment_page_integrity_check'] = $this->checkRequirement($settings_url);

    $counts = $this->inventory->counts();
    $alerts = $this->alertManager->countUnresolved();
    $severity = RequirementSeverity::OK;
    if ($alerts['critical'] > 0) {
      $severity = RequirementSeverity::Error;
    }
    elseif ($counts['pending'] > 0 || $counts['changed'] > 0 || $alerts['warning'] > 0) {
      $severity = RequirementSeverity::Warning;
    }
    $requirements['commerce_payment_page_integrity_inventory'] = [
      'title' => $this->t('Payment page scripts'),
      'value' => $this->t('@authorized authorized, @pending awaiting review, @changed changed; @critical critical and @warning warning alerts unresolved', [
        '@authorized' => $counts['authorized'],
        '@pending' => $counts['pending'],
        '@changed' => $counts['changed'],
        '@critical' => $alerts['critical'],
        '@warning' => $alerts['warning'],
      ]),
      'description' => $severity === RequirementSeverity::OK ? NULL : $this->t('<a href=":url">Review the payment page integrity overview.</a>', [':url' => $overview]),
      'severity' => $severity,
    ];

    if (!$this->pageResolver->all()) {
      $requirements['commerce_payment_page_integrity_pages'] = [
        'title' => $this->t('Payment pages'),
        'value' => $this->t('None found'),
        'description' => $this->t('No enabled checkout flow has a step this module treats as a payment page, and no route is marked. <a href=":url">Review the payment page settings.</a>', [':url' => $settings_url]),
        'severity' => RequirementSeverity::Error,
      ];
    }

    foreach ($this->pageResolver->providers() as $provider) {
      $requirements += $provider->requirements();
    }

    if (!$settings->get('alerts.emails') && (string) $this->configFactory->get('system.site')->get('mail') === '') {
      $requirements['commerce_payment_page_integrity_alerts'] = [
        'title' => $this->t('Payment page integrity alerts'),
        'value' => $this->t('No recipient'),
        'description' => $this->t('Alerts are only logged: neither an alert recipient nor a site email address is set. <a href=":url">Add recipients.</a>', [':url' => $settings_url]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    return $requirements;
  }

  /**
   * Builds the scheduled check requirement.
   *
   * @param string $settings_url
   *   The settings URL.
   *
   * @return array<string, mixed>
   *   The requirement.
   */
  protected function checkRequirement(string $settings_url): array {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $requirement = ['title' => $this->t('Payment page change and tamper check')];
    $interval = (int) $settings->get('monitor.interval');
    if (!$settings->get('monitor.enabled')) {
      return $requirement + [
        'value' => $this->t('Disabled'),
        'description' => $this->t('PCI DSS 11.6.1 needs the check to run at least weekly. <a href=":url">Enable it.</a>', [':url' => $settings_url]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    if ($interval > 604800 && trim((string) $settings->get('monitor.risk_analysis_reference')) === '') {
      return $requirement + [
        'value' => $this->t('Interval not justified'),
        'description' => $this->t('The check runs less often than weekly but no targeted risk analysis is recorded.'),
        'severity' => RequirementSeverity::Error,
      ];
    }
    $last = $this->state->get(IntegrityCheck::STATE_LAST);
    $success = (int) $this->state->get(IntegrityCheck::STATE_LAST_SUCCESS, 0);
    if (!is_array($last)) {
      return $requirement + [
        'value' => $this->t('Not run yet'),
        'description' => $this->t('It runs at the next cron run, or run it now from the overview.'),
        'severity' => RequirementSeverity::Warning,
      ];
    }
    if (($last['status'] ?? '') === 'failed') {
      return $requirement + [
        'value' => $this->t('Failed @ago ago', ['@ago' => AdminFormatter::diff($this->dateFormatter->formatTimeDiffSince((int) $last['started']))]),
        'description' => StoredMessage::text($last['message_template'] ?? NULL, (string) ($last['message'] ?? '')),
        'severity' => RequirementSeverity::Error,
      ];
    }
    // A day of grace covers a cron schedule that drifts.
    if ($success > 0 && $this->time->getCurrentTime() - $success > $interval + 86400) {
      return $requirement + [
        'value' => $this->t('Overdue'),
        'description' => $this->t('The last successful check was @ago ago; it should run every @interval. Check that cron runs.', [
          '@ago' => AdminFormatter::diff($this->dateFormatter->formatTimeDiffSince($success)),
          '@interval' => $this->dateFormatter->formatInterval($interval),
        ]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    return $requirement + [
      'value' => $this->t('Last run @ago ago: @message', [
        '@ago' => AdminFormatter::diff($this->dateFormatter->formatTimeDiffSince((int) $last['started'])),
        '@message' => StoredMessage::text($last['message_template'] ?? NULL, (string) ($last['message'] ?? '')),
      ]),
      'severity' => in_array($last['status'] ?? '', ['findings', 'incomplete'], TRUE) ? RequirementSeverity::Warning : RequirementSeverity::OK,
    ];
  }

}
