<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\EventSubscriber\SettingsChangeSubscriber;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Removing the protection by configuration is never silent.
 *
 * PCI DSS 11.6.1's customized approach asks that anti-skimming measures
 * cannot be removed from payment pages without a prompt alert. A page
 * excluded from the settings loses its policy and its check; this proves
 * that however the settings are changed, a person is told.
 */
#[CoversClass(SettingsChangeSubscriber::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class SettingsChangeTest extends IntegrityKernelTestBase {

  /**
   * Weakening changes are recorded key by key and raise a critical alert.
   */
  public function testWeakeningIsRecordedAndAlerted(): void {
    $this->config('commerce_payment_page_integrity.settings')
      ->set('pages.excluded', ['checkout.default.review', 'checkout.default.order_information'])
      ->set('policy.strict_dynamic', FALSE)
      ->set('monitor.enabled', FALSE)
      ->set('policy.allow_unsafe_eval', TRUE)
      ->set('alerts.emails', [])
      ->save();

    $events = $this->container()->get(EventLog::class)->load(['type' => 'settings_changed'], 10);
    $this->assertCount(1, $events);
    $weakened = $events[0]['data']['weakened'];
    sort($weakened);
    $this->assertSame(['monitor.enabled', 'pages.excluded', 'policy.allow_unsafe_eval', 'policy.strict_dynamic'], $weakened);
    $this->assertSame(['before' => TRUE, 'after' => FALSE], $events[0]['data']['changes']['monitor.enabled']);

    $alerts = $this->container()->get(AlertManager::class)->list(['type' => 'settings_weakened'], NULL);
    $this->assertCount(1, $alerts);
    $this->assertSame('critical', $alerts[0]['severity']);
    $this->assertStringContainsString('pages.excluded', (string) $alerts[0]['summary']);
    $this->assertStringContainsString('monitor.enabled', (string) $alerts[0]['summary']);
  }

  /**
   * Tightening is recorded, and is not a weakening.
   */
  public function testHardeningIsRecordedWithoutCriticalAlert(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'enforce')->save();
    $events = $this->container()->get(EventLog::class)->load(['type' => 'settings_changed'], 10);
    $this->assertCount(1, $events);
    $this->assertSame([], $events[0]['data']['weakened']);
    $alerts = $this->container()->get(AlertManager::class);
    $this->assertSame([], $alerts->list(['type' => 'settings_weakened'], NULL));
    $this->assertCount(1, $alerts->list(['type' => 'settings_changed'], NULL));

    // The way back is a weakening.
    $this->config('commerce_payment_page_integrity.settings')->set('mode', 'report_only')->save();
    $this->assertCount(1, $alerts->list(['type' => 'settings_weakened'], NULL));
  }

  /**
   * A configuration import is recorded as such, and alerts the same way.
   */
  public function testConfigurationImportIsNotInvisible(): void {
    $this->container()->get('config.installer')->setSyncing(TRUE);
    $this->config('commerce_payment_page_integrity.settings')->set('pages.excluded', ['checkout.default.review'])->save();
    $this->container()->get('config.installer')->setSyncing(FALSE);

    $events = $this->container()->get(EventLog::class)->load(['type' => 'settings_changed'], 10);
    $this->assertCount(1, $events);
    $this->assertSame('configuration import', $events[0]['data']['via']);
    $this->assertCount(1, $this->container()->get(AlertManager::class)->list(['type' => 'settings_weakened'], NULL));
  }

  /**
   * Which changes count as weakening.
   */
  public function testWhatWeakens(): void {
    $this->assertTrue(SettingsChangeSubscriber::weakens('mode', 'enforce', 'report_only'));
    $this->assertTrue(SettingsChangeSubscriber::weakens('mode', 'report_only', 'inventory'));
    $this->assertFalse(SettingsChangeSubscriber::weakens('mode', 'inventory', 'enforce'));
    $this->assertTrue(SettingsChangeSubscriber::weakens('pages.excluded', [], ['checkout.default.review']));
    $this->assertFalse(SettingsChangeSubscriber::weakens('pages.excluded', ['checkout.default.review'], []));
    $both = ['content-security-policy', 'x-frame-options'];
    $this->assertTrue(SettingsChangeSubscriber::weakens('monitor.headers', $both, ['x-frame-options']));
    $this->assertFalse(SettingsChangeSubscriber::weakens('monitor.headers', ['x-frame-options'], $both));
    $this->assertTrue(SettingsChangeSubscriber::weakens('monitor.interval', 86400, 1209600));
    $this->assertFalse(SettingsChangeSubscriber::weakens('monitor.interval', 1209600, 86400));
    $this->assertTrue(SettingsChangeSubscriber::weakens('policy.changed_script_action', 'block', 'allow'));
    $this->assertTrue(SettingsChangeSubscriber::weakens('alerts.retention_days', 400, 365));
    $this->assertFalse(SettingsChangeSubscriber::weakens('alerts.email_hourly_limit', 20, 30));
  }

}
