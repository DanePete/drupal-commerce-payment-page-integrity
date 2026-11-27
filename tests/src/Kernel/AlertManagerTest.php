<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Event\AlertRaisedEvent;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\Core\Test\AssertMailTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests raising, deduplicating, emailing and answering alerts.
 */
#[CoversClass(AlertManager::class)]
#[CoversClass(AlertRaisedEvent::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class AlertManagerTest extends IntegrityKernelTestBase {

  use AssertMailTrait;

  /**
   * The alert manager.
   */
  protected AlertManager $alerts;

  /**
   * Events received.
   *
   * @var list<\Drupal\commerce_payment_page_integrity\Event\AlertRaisedEvent>
   */
  protected array $received = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('system.site')->set('name', 'Northwind Outfitters')->set('mail', 'site@example.test')->save();
    $this->config('commerce_payment_page_integrity.settings')->set('alerts.emails', [
      'security@example.test',
      'oncall@example.test',
    ])->save();
    $this->alerts = $this->container()->get(AlertManager::class);
    $this->container()->get('event_dispatcher')->addListener(AlertRaisedEvent::NAME, function (AlertRaisedEvent $event): void {
      $this->received[] = $event;
    });
  }

  /**
   * A new alert is stored, logged, emailed and dispatched; repeats are not.
   */
  public function testRaiseAndDeduplicate(): void {
    $id = $this->alerts->raise('script_changed', 'key-1', AlertSeverity::Warning, "Script changed\r\nBcc: victim@example.test", ['current' => 'sha384-x'], 'checkout.default.review', NULL);
    $alert = $this->alerts->load($id);
    $this->assertNotNull($alert);
    $this->assertSame('open', $alert['status']);
    $this->assertSame(1, (int) $alert['notified']);
    $this->assertSame(['current' => 'sha384-x'], $alert['details']);

    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $this->assertSame('security@example.test, oncall@example.test', $mails[0]['to']);
    $this->assertStringNotContainsString("\n", (string) $mails[0]['subject'], 'Untrusted text cannot add mail headers.');
    $this->assertStringContainsString('[Northwind Outfitters] Payment page integrity alert: Script changed', (string) $mails[0]['subject']);
    $this->assertStringContainsString('/admin/commerce/config/payment/page-integrity/alerts/' . $id, (string) $mails[0]['body']);
    $this->assertCount(1, $this->received);
    $this->assertSame($id, $this->received[0]->alertId);
    $this->assertSame(AlertSeverity::Warning, $this->received[0]->severity);

    // A repeat counts, escalates if more severe, and sends nothing.
    $this->assertSame($id, $this->alerts->raise('script_changed', 'key-1', AlertSeverity::Notice, 'Again', [], NULL, NULL));
    $this->assertSame($id, $this->alerts->raise('script_changed', 'key-1', AlertSeverity::Critical, 'Again', [], NULL, NULL));
    $alert = $this->alerts->load($id);
    $this->assertNotNull($alert);
    $this->assertSame(3, (int) $alert['occurrences']);
    $this->assertSame('critical', $alert['severity']);
    $this->assertCount(1, $this->getMails());
    $this->assertCount(1, $this->received);
    // (The settings saved in setUp() left a notice of their own.)
    $counts = $this->alerts->countUnresolved();
    $this->assertSame(1, $counts['critical']);
    $this->assertSame(0, $counts['warning']);

    // Another subject is another alert.
    $this->assertNotSame($id, $this->alerts->raise('script_changed', 'key-2', AlertSeverity::Warning, 'Other', [], NULL, NULL));
  }

  /**
   * Responses are recorded with who, when and why.
   */
  public function testRespond(): void {
    $responder = $this->createUser(['respond to payment page integrity alerts']);
    $id = $this->alerts->raise('violation', 'k', AlertSeverity::Warning, 'Blocked script', [], NULL, NULL);
    $this->alerts->respond($id, 'acknowledged', 'Looking into it.', $responder);
    $alert = $this->alerts->load($id);
    $this->assertNotNull($alert);
    $this->assertSame('acknowledged', $alert['status']);
    $this->assertSame((int) $responder->id(), (int) $alert['responded_by']);
    $this->assertSame('Looking into it.', $alert['response_note']);

    // An acknowledged alert still absorbs repeats.
    $this->assertSame($id, $this->alerts->raise('violation', 'k', AlertSeverity::Warning, 'Blocked script', [], NULL, NULL));

    $this->alerts->respond($id, 'resolved', 'A browser extension; no action.', $responder);
    $this->assertSame('resolved', $this->alerts->load($id)['status'] ?? NULL);
    // Once resolved, the same finding is a new alert.
    $this->assertNotSame($id, $this->alerts->raise('violation', 'k', AlertSeverity::Warning, 'Blocked script', [], NULL, NULL));

    $types = array_column($this->container()->get(EventLog::class)->load(['alert_id' => $id], 10), 'type');
    $this->assertSame(['alert_resolved', 'alert_acknowledged', 'alert_raised'], $types);

    $this->expectException(\InvalidArgumentException::class);
    $this->alerts->respond($id, 'ignored', '', $responder);
  }

  /**
   * The hourly limit holds email back for the digest.
   */
  public function testEmailLimitAndDigest(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('alerts.email_hourly_limit', 2)->save();
    for ($i = 1; $i <= 5; $i++) {
      $this->alerts->raise('violation', 'k' . $i, AlertSeverity::Warning, 'Blocked script ' . $i, [], NULL, NULL);
    }
    $this->alerts->raise('initial_inventory', 'initial', AlertSeverity::Notice, 'Found scripts', [], NULL, NULL);
    $this->assertCount(2, $this->getMails());

    $this->assertSame(3, $this->alerts->sendDigest(), 'Three warnings were held back; the notice is below the email severity.');
    $mails = $this->getMails();
    $this->assertCount(3, $mails);
    $this->assertStringContainsString('3 payment page integrity alerts', (string) $mails[2]['subject']);
    $this->assertStringContainsString('Blocked script 5', (string) $mails[2]['body']);
    $this->assertSame(0, $this->alerts->sendDigest(), 'Nothing is sent twice.');
  }

  /**
   * Recipients fall back to the site address; notices can be emailed too.
   */
  public function testRecipientsAndSeverity(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('alerts.emails', [])->set('alerts.email_min_severity', 'notice')->save();
    $this->assertSame(['site@example.test'], $this->alerts->recipients());
    $this->alerts->raise('initial_inventory', 'initial', AlertSeverity::Notice, 'Found scripts', [], NULL, NULL);
    $this->assertSame('site@example.test', $this->getMails()[0]['to']);

    // Raising the threshold weakens the alerting, so that is emailed itself.
    $this->config('commerce_payment_page_integrity.settings')->set('alerts.email_min_severity', 'critical')->save();
    $before = count($this->getMails());
    $this->alerts->raise('violation', 'x', AlertSeverity::Warning, 'Blocked', [], NULL, NULL);
    $this->assertCount($before, $this->getMails(), 'Warnings are not emailed when only critical alerts are.');
  }

  /**
   * Only old resolved alerts are purged; recovery resolves automatically.
   */
  public function testPurgeAndResolveOpen(): void {
    $old = $this->alerts->raise('check_failed', 'scheduled_check', AlertSeverity::Critical, 'Check failed', [], NULL, NULL);
    // The system only notes that the condition cleared; the alert stays open.
    $this->assertSame(1, $this->alerts->resolveOpen('check_failed', 'scheduled_check', 'A later check ran.'));
    $this->assertSame('open', $this->alerts->load($old)['status'] ?? NULL);
    $this->assertGreaterThan(0, (int) ($this->alerts->load($old)['cleared_at'] ?? 0));
    $this->assertSame(0, $this->alerts->resolveOpen('check_failed', 'no-such-subject', 'Nothing open.'));
    $this->alerts->respond($old, 'resolved', 'Cron was down; it runs again.', $this->createUser());
    $open = $this->alerts->raise('violation', 'y', AlertSeverity::Warning, 'Open', [], NULL, NULL);
    \Drupal::database()->update('cppi_alert')->fields(['updated' => 1000])->execute();
    $this->assertSame(1, $this->alerts->purge(2000));
    $this->assertNull($this->alerts->load($old));
    $this->assertNotNull($this->alerts->load($open), 'Unresolved alerts are never purged.');
  }

}
