<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Controller;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * The overview screen: where the merchant stands and what to do next.
 */
class OverviewController extends ControllerBase {

  use AutowireTrait;

  /**
   * Constructs an OverviewController.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck $check
   *   The scheduled check.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\PageRepository $pages
   *   The page repository.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected ScriptInventory $inventory,
    protected AlertManager $alertManager,
    protected IntegrityCheck $check,
    protected PageRepository $pages,
    protected SensitivePageResolver $pageResolver,
    protected AdminFormatter $formatter,
  ) {}

  /**
   * Builds the overview.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function overview(): array {
    $settings = $this->config('commerce_payment_page_integrity.settings');
    $counts = $this->inventory->counts();
    $alerts = $this->alertManager->countUnresolved();
    $last = $this->state()->get(IntegrityCheck::STATE_LAST);
    $pages = $this->pageResolver->all();
    $states = $this->pages->loadAll();
    $unreviewed = 0;
    foreach ($pages as $page) {
      // A page the check never requests never gets a baseline to review.
      if (!$page->probeable) {
        continue;
      }
      $state = $states[$page->id] ?? NULL;
      if ($state === NULL || $state['baseline_headers'] === NULL || $state['baseline_by'] === 0) {
        $unreviewed++;
      }
    }

    $mode = (string) $settings->get('mode');
    $rows = [];
    $rows[] = [$this->t('Payment page policy'), $this->formatter->mode($mode)];
    $rows[] = [
      $this->t('Scripts'),
      $this->t('@authorized authorized, @pending awaiting review, @rejected rejected, @changed changed since authorization', [
        '@authorized' => $counts['authorized'],
        '@pending' => $counts['pending'],
        '@rejected' => $counts['rejected'],
        '@changed' => $counts['changed'],
      ]),
    ];
    $rows[] = [
      $this->t('Unresolved alerts'),
      $this->t('@critical critical, @warnings, @notices', [
        '@critical' => $alerts['critical'],
        '@warnings' => $this->formatPlural($alerts['warning'], '1 warning', '@count warnings'),
        '@notices' => $this->formatPlural($alerts['notice'], '1 notice', '@count notices'),
      ]),
    ];
    $rows[] = [
      $this->t('Payment pages'),
      $this->formatPlural(count($pages), '1 page, @unreviewed without a reviewed header baseline', '@count pages, @unreviewed without a reviewed header baseline', ['@unreviewed' => $unreviewed]),
    ];
    $rows[] = [
      $this->t('Last change and tamper check'),
      is_array($last)
        ? $this->t('@when (@trigger): @message', [
          '@when' => $this->formatter->ago((int) $last['started']),
          '@trigger' => $this->formatter->trigger((string) ($last['trigger'] ?? '')),
          '@message' => StoredMessage::text($last['message_template'] ?? NULL, (string) ($last['message'] ?? '')),
        ])
        : $this->t('Never run'),
    ];
    $rows[] = [
      $this->t('Check schedule'),
      $settings->get('monitor.enabled')
        ? $this->formatter->every((int) $settings->get('monitor.interval'))
        : $this->t('Disabled: nothing satisfies PCI DSS 11.6.1 until it is enabled'),
    ];

    $build = [
      '#cache' => [
        // Counts and the last check change outside any entity; the page is
        // cheap, so it is simply not cached.
        'max-age' => 0,
      ],
    ];
    // What needs a response today is said first, in the theme's own message
    // style, rather than left for the merchant to find in the table.
    $messages = [];
    if ($alerts['critical'] > 0) {
      $messages['error'][] = $this->formatPlural($alerts['critical'], 'There is 1 unresolved critical alert.', 'There are @count unresolved critical alerts.');
    }
    if (is_array($last) && ($last['status'] ?? '') === 'failed') {
      $messages['error'][] = $this->t('The last change and tamper check failed: @message', [
        '@message' => StoredMessage::text($last['message_template'] ?? NULL, (string) ($last['message'] ?? '')),
      ]);
    }
    if (!$settings->get('monitor.enabled')) {
      $messages['warning'][] = $this->t('The scheduled change and tamper check is disabled.');
    }
    if ($messages) {
      $build['messages'] = [
        '#theme' => 'status_messages',
        '#message_list' => $messages,
        '#status_headings' => [
          'error' => $this->t('Error message'),
          'warning' => $this->t('Warning message'),
        ],
      ];
    }
    $build['intro'] = [
      '#markup' => '<p>' . $this->t('This page tracks PCI DSS 4.0.1 requirements 6.4.3 (every payment page script inventoried, justified, authorized and integrity-checked) and 11.6.1 (changes to payment page scripts and security headers detected and alerted at least weekly).') . '</p>',
    ];
    $build['status'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Current state'),
      '#header' => [$this->t('Item'), $this->t('State')],
      '#rows' => $rows,
    ]);

    $steps = $this->nextSteps($mode, $counts, $alerts, $unreviewed, is_array($last), (bool) $settings->get('monitor.enabled'));
    $build['next'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Next steps'),
      '#items' => $steps ?: [$this->t('Nothing needs attention. Keep responding to alerts as they arrive.')],
    ];
    return $build;
  }

  /**
   * Suggests what to do next, in the order it should be done.
   *
   * @param string $mode
   *   The policy mode.
   * @param array<string, int> $counts
   *   Inventory counts.
   * @param array<string, int> $alerts
   *   Unresolved alert counts.
   * @param int $unreviewed
   *   Pages without a reviewed baseline.
   * @param bool $checked
   *   Whether a check has ever run.
   * @param bool $monitoring
   *   Whether the scheduled check is enabled.
   *
   * @return list<array<string, mixed>>
   *   Links.
   */
  protected function nextSteps(string $mode, array $counts, array $alerts, int $unreviewed, bool $checked, bool $monitoring): array {
    $steps = [];
    if ($alerts['critical'] > 0) {
      $steps[] = $this->link($this->formatPlural($alerts['critical'], 'Respond to the critical alert.', 'Respond to @count critical alerts.'), 'commerce_payment_page_integrity.alerts', ['severity' => 'critical']);
    }
    if (!$monitoring) {
      $steps[] = $this->link($this->t('Enable the scheduled change and tamper check.'), 'commerce_payment_page_integrity.settings');
    }
    elseif (!$checked) {
      $steps[] = $this->link($this->t('Run the first check to inventory the payment pages.'), 'commerce_payment_page_integrity.run_check');
    }
    if ($counts['pending'] > 0) {
      $steps[] = $this->link($this->formatPlural($counts['pending'], 'Review 1 script awaiting authorization.', 'Review @count scripts awaiting authorization.'), 'commerce_payment_page_integrity.scripts', ['status' => 'pending']);
    }
    if ($counts['changed'] > 0) {
      $steps[] = $this->link($this->formatPlural($counts['changed'], 'Re-authorize or investigate 1 changed script.', 'Re-authorize or investigate @count changed scripts.'), 'commerce_payment_page_integrity.scripts', ['status' => 'changed']);
    }
    if ($unreviewed > 0) {
      $steps[] = $this->link($this->formatPlural($unreviewed, 'Review the security header baseline of 1 page.', 'Review the security header baseline of @count pages.'), 'commerce_payment_page_integrity.pages');
    }
    if ($mode === 'inventory' && $counts['authorized'] > 0 && $counts['pending'] === 0) {
      $steps[] = $this->link($this->t('Switch the payment page policy to report-only.'), 'commerce_payment_page_integrity.settings');
    }
    if ($mode === 'report_only' && $counts['pending'] === 0 && $alerts['warning'] === 0) {
      $steps[] = $this->link($this->t('When report-only has run cleanly for a while, enforce the policy.'), 'commerce_payment_page_integrity.settings');
    }
    return $steps;
  }

  /**
   * Builds a link render array.
   *
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $text
   *   The link text.
   * @param string $route
   *   The route.
   * @param array<string, scalar> $query
   *   Query parameters.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  protected function link(TranslatableMarkup $text, string $route, array $query = []): array {
    return [
      '#type' => 'link',
      '#title' => $text,
      '#url' => Url::fromRoute($route, [], ['query' => $query]),
    ];
  }

}
