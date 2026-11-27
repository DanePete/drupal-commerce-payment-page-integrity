<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Hook;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\commerce_payment_page_integrity\Report\ViolationRecorder;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\Core\Utility\Error;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations: help, cron and mail.
 */
class PaymentPageIntegrityHooks {

  use StringTranslationTrait;

  /**
   * The shortest retention of alerts and history, in days (PCI DSS 10.5.1).
   */
  public const int MIN_RETENTION_DAYS = 365;

  /**
   * State key: when the history chain was last verified.
   */
  public const string VERIFIED_STATE = 'commerce_payment_page_integrity.history_verified';

  /**
   * Constructs PaymentPageIntegrityHooks.
   *
   * @param \Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck $check
   *   The scheduled check.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\Report\ViolationRecorder $violationRecorder
   *   The violation recorder.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The module's logger channel.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   */
  public function __construct(
    protected IntegrityCheck $check,
    protected AlertManager $alertManager,
    protected ViolationRecorder $violationRecorder,
    protected EventLog $eventLog,
    protected ConfigFactoryInterface $configFactory,
    protected TimeInterface $time,
    #[Autowire(service: 'logger.channel.commerce_payment_page_integrity')]
    protected LoggerInterface $logger,
    protected StateInterface $state,
  ) {}

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): ?string {
    if ($route_name !== 'help.page.commerce_payment_page_integrity') {
      return NULL;
    }
    $overview = Url::fromRoute('commerce_payment_page_integrity.overview')->toString();
    $settings = Url::fromRoute('commerce_payment_page_integrity.settings')->toString();
    $output = '<h2>' . $this->t('About') . '</h2>';
    $output .= '<p>' . $this->t('Commerce Payment Page Integrity helps a Drupal Commerce store meet PCI DSS 4.0.1 requirements 6.4.3 and 11.6.1, which govern the scripts that run on payment pages. It inventories every script on the checkout order information, review and payment steps and the add-payment-method form (and any other page you mark), records a written justification and an authorization for each, builds a Content-Security-Policy from the authorized inventory, and detects new and changed scripts and security headers.') . '</p>';
    $output .= '<h2>' . $this->t('Uses') . '</h2>';
    $output .= '<dl>';
    $output .= '<dt>' . $this->t('Inventory and authorize scripts (6.4.3)') . '</dt>';
    $output .= '<dd>' . $this->t('Scripts are found in customer page views and by the scheduled check. Review each one on the <a href=":url">overview</a>, write why it is needed, and authorize or reject it. Users need the "Authorize payment page scripts" permission.', [':url' => $overview]) . '</dd>';
    $output .= '<dt>' . $this->t('Roll out the policy') . '</dt>';
    $output .= '<dd>' . $this->t('Start in inventory mode, switch to report-only once the inventory is reviewed, and enforce once report-only runs cleanly. Change the mode in the <a href=":url">settings</a>.', [':url' => $settings]) . '</dd>';
    $output .= '<dt>' . $this->t('Detect changes (11.6.1)') . '</dt>';
    $output .= '<dd>' . $this->t('A scheduled check requests each payment page over HTTP as a signed-in customer with a cart, compares its security headers and every script with the authorized baseline, and alerts by email and in the log. Browsers report policy violations to the site as well.') . '</dd>';
    $output .= '<dt>' . $this->t('Give the assessor evidence') . '</dt>';
    $output .= '<dd>' . $this->t('The Export tab downloads the inventory, change history, alerts with their responses, violation reports and page baselines as CSV or JSON.') . '</dd>';
    $output .= '</dl>';
    $output .= '<p>' . $this->t("The module is one control among several. It does not cover scripts inside a payment provider's own iframe or hosted page, does not replace your policies, procedures and incident response, and does not make a site compliant by itself. The README explains what remains your responsibility.") . '</p>';
    return $output;
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $now = $this->time->getCurrentTime();
    try {
      // A stopped cron is the likeliest way the weekly check silently stops;
      // the first cron run after a gap says so before it catches up.
      $this->check->alertIfOverdue();
      if ($this->check->isDue()) {
        $this->check->run('cron');
      }
    }
    catch (\Throwable $e) {
      // The check records its own failures; this only guards cron itself.
      Error::logException($this->logger, $e);
    }
    $this->verifyHistory($now);
    $this->violationRecorder->purge($now - 86400 * max(1, (int) $settings->get('reporting.retention_days')));
    // PCI DSS 10.5.1 keeps audit history for at least twelve months.
    $retention = 86400 * max(self::MIN_RETENTION_DAYS, (int) $settings->get('alerts.retention_days'));
    $this->alertManager->purge($now - $retention);
    $this->eventLog->purge($now - $retention);
    $this->alertManager->sendDigest();
  }

  /**
   * Checks the history chain once a day, and alerts when it is broken.
   *
   * @param int $now
   *   The current time.
   */
  protected function verifyHistory(int $now): void {
    if ($now - (int) $this->state->get(self::VERIFIED_STATE, 0) < 86400) {
      return;
    }
    $this->state->set(self::VERIFIED_STATE, $now);
    $result = $this->eventLog->verify();
    $this->logger->info('Payment page integrity history: @rows rows, chain @status, head @head.', [
      '@rows' => $result['rows'],
      '@status' => $result['intact'] ? 'intact' : 'broken at row ' . $result['first_broken'],
      '@head' => substr($result['head'], 0, 16),
    ]);
    if (!$result['intact']) {
      $this->alertManager->raise('history_tampered', 'chain:' . $result['first_broken'], AlertSeverity::Critical,
        new TranslatableMarkup('The change history was altered: row @row was changed, or rows before it were deleted, outside this module. Compare it with the history in the site log and find out who has write access to the database.', [
          '@row' => (string) $result['first_broken'],
        ]),
        ['first_broken' => $result['first_broken']]);
    }
  }

  /**
   * Implements hook_mail().
   *
   * @param string $key
   *   Either "alert" or "digest".
   * @param array<string, mixed> $message
   *   The message.
   * @param array<string, mixed> $params
   *   The parameters: "alerts", a list of alert rows.
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $site = (string) $this->configFactory->get('system.site')->get('name');
    $alerts = array_values(array_filter((array) ($params['alerts'] ?? []), 'is_array'));
    if (!$alerts) {
      return;
    }
    $options = ['langcode' => $message['langcode'] ?? NULL];
    $base_url = trim((string) $this->configFactory->get('commerce_payment_page_integrity.settings')->get('monitor.base_url'));
    $url_options = ['absolute' => TRUE] + ($base_url !== '' ? ['base_url' => rtrim($base_url, '/')] : []);

    if ($key === 'alert') {
      $alert = $alerts[0];
      // Summaries can quote values from browser reports; never let them
      // break out of the subject line.
      $summary = (string) preg_replace('/[\r\n\t]+/', ' ', mb_strimwidth(StoredMessage::text($alert['summary_template'] ?? NULL, (string) $alert['summary'], $options), 0, 120, '…'));
      $message['subject'] = $this->t('[@site] Payment page integrity alert: @summary', [
        '@site' => $site,
        '@summary' => $summary,
      ], $options);
    }
    else {
      $message['subject'] = $this->t('[@site] @count payment page integrity alerts', [
        '@site' => $site,
        '@count' => count($alerts),
      ], $options);
    }
    $message['body'][] = $this->t('The payment page integrity monitor of @site raised the following alerts. Investigate each one and record your response on the alert page.', ['@site' => $site], $options);
    foreach ($alerts as $alert) {
      $lines = [
        $this->t('Severity: @severity', ['@severity' => AlertSeverity::tryFrom((string) $alert['severity'])?->label($options) ?? $alert['severity']], $options),
        $this->t('Alert: @summary', [
          '@summary' => (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', StoredMessage::text($alert['summary_template'] ?? NULL, (string) $alert['summary'], $options)),
        ], $options),
        $this->t('Raised: @time UTC', ['@time' => gmdate('Y-m-d H:i', (int) $alert['created'])], $options),
        $this->t('Details and response: @url', ['@url' => Url::fromRoute('commerce_payment_page_integrity.alert', ['alert_id' => (int) $alert['id']], $url_options)->toString()], $options),
      ];
      $message['body'][] = implode("\n", array_map('strval', $lines));
    }
    $remaining = (int) ($params['remaining'] ?? 0);
    if ($remaining > 0) {
      $message['body'][] = $this->formatPlural($remaining, '1 more alert is waiting; see the alerts page.', '@count more alerts are waiting; see the alerts page.', [], $options);
    }
  }

}
