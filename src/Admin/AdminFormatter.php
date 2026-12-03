<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Admin;

use Drupal\commerce_payment_page_integrity\Alert\AlertSeverity;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Datetime\FormattedDateDiff;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\UserInterface;

/**
 * Shared formatting for the admin screens.
 *
 * Status is always given as text, never by color alone; values that came
 * from pages or browser reports are returned as plain text for the render
 * system to escape.
 */
class AdminFormatter {

  use StringTranslationTrait;

  /**
   * Page labels, once loaded.
   *
   * @var array<string, string>|null
   */
  protected ?array $pageLabels = NULL;

  /**
   * Constructs an AdminFormatter.
   *
   * @param \Drupal\Core\Datetime\DateFormatterInterface $dateFormatter
   *   The date formatter.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The payment page resolver.
   */
  public function __construct(
    protected DateFormatterInterface $dateFormatter,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected SensitivePageResolver $pageResolver,
  ) {}

  /**
   * Formats a timestamp, or "Never" for 0.
   *
   * @param int $timestamp
   *   The timestamp.
   */
  public function time(int $timestamp): string|TranslatableMarkup {
    return $timestamp > 0 ? $this->dateFormatter->format($timestamp, 'short') : $this->t('Never');
  }

  /**
   * Formats a timestamp relative to now, for example "3 hours ago".
   *
   * @param int $timestamp
   *   The timestamp.
   */
  public function ago(int $timestamp): string|TranslatableMarkup {
    return $timestamp > 0 ? $this->t('@interval ago', ['@interval' => self::diff($this->dateFormatter->formatTimeDiffSince($timestamp, ['granularity' => 1]))]) : $this->t('Never');
  }

  /**
   * Returns the text of a formatted time difference.
   *
   * @param \Drupal\Core\Datetime\FormattedDateDiff|\Stringable|string $diff
   *   What DateFormatterInterface::formatTimeDiffSince() returned; for a
   *   zero difference that is translatable markup rather than a string.
   */
  public static function diff(FormattedDateDiff|\Stringable|string $diff): string {
    return $diff instanceof FormattedDateDiff ? $diff->getString() : (string) $diff;
  }

  /**
   * Formats how often something repeats, for example "Every day".
   *
   * @param int $seconds
   *   The interval.
   */
  public function every(int $seconds): TranslatableMarkup {
    return match (TRUE) {
      $seconds > 0 && $seconds % 604800 === 0 => $this->formatPlural(intdiv($seconds, 604800), 'Every week', 'Every @count weeks'),
      $seconds > 0 && $seconds % 86400 === 0 => $this->formatPlural(intdiv($seconds, 86400), 'Every day', 'Every @count days'),
      $seconds > 0 && $seconds % 3600 === 0 => $this->formatPlural(intdiv($seconds, 3600), 'Every hour', 'Every @count hours'),
      default => $this->t('Every @interval', ['@interval' => $this->dateFormatter->formatInterval($seconds)]),
    };
  }

  /**
   * Returns the label of a change history event type.
   *
   * @param string $type
   *   The event type.
   */
  public function eventType(string $type): string|TranslatableMarkup {
    return match ($type) {
      'authorized' => $this->t('Authorized'),
      'rejected' => $this->t('Rejected'),
      'revoked' => $this->t('Authorization revoked'),
      'added' => $this->t('Added by hand'),
      'discovered' => $this->t('First seen'),
      'content_changed' => $this->t('Content changed'),
      'script_removed' => $this->t('Removed from a page'),
      'baseline_accepted' => $this->t('Header baseline accepted'),
      'baseline_recorded' => $this->t('Header baseline recorded'),
      'mode_changed' => $this->t('Policy mode changed'),
      'alert_raised' => $this->t('Alert raised'),
      'alert_acknowledged' => $this->t('Alert acknowledged'),
      'alert_resolved' => $this->t('Alert resolved'),
      'alert_cleared' => $this->t('Alert condition cleared'),
      'settings_changed' => $this->t('Settings changed'),
      'check_run' => $this->t('Check run'),
      'evidence_exported' => $this->t('Evidence exported'),
      default => $type,
    };
  }

  /**
   * Returns a render array for a path, URL, hash or code sample.
   *
   * These read left to right in every language; marking them so keeps a
   * right-to-left page from reordering their punctuation.
   *
   * @param string $text
   *   The text, printed as plain text.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function code(string $text): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'span',
      '#plain_text' => $text,
      '#attributes' => ['dir' => 'ltr'],
    ];
  }

  /**
   * Returns the label of a page's last check result.
   *
   * @param string|null $status
   *   The stored status, NULL when never checked.
   */
  public function checkResult(?string $status): TranslatableMarkup {
    return match ($status) {
      'ok' => $this->t('No changes'),
      'changed', 'findings' => $this->t('Findings'),
      'failed' => $this->t('Could not be checked'),
      'incomplete' => $this->t('Checked only in part'),
      default => $this->t('Not checked yet'),
    };
  }

  /**
   * Returns what started a check run.
   *
   * @param string $trigger
   *   The trigger: cron, manual or drush.
   */
  public function trigger(string $trigger): string|TranslatableMarkup {
    return match ($trigger) {
      'cron' => $this->t('by cron'),
      'manual' => $this->t('run from this screen'),
      'drush' => $this->t('run with Drush'),
      default => $trigger,
    };
  }

  /**
   * Returns the label of an alert type.
   *
   * @param string $type
   *   The alert type.
   */
  public function alertType(string $type): string|TranslatableMarkup {
    return match ($type) {
      'check_failed' => $this->t('The scheduled check could not run'),
      'page_check_failed' => $this->t('A payment page could not be checked'),
      'policy_missing' => $this->t('Payment page policy missing'),
      'header_changed' => $this->t('Security header changed'),
      'unauthorized_script' => $this->t('New unauthorized script'),
      'unauthorized_present' => $this->t('Unauthorized scripts on a page'),
      'rejected_script' => $this->t('Rejected script on a page'),
      'refused_script' => $this->t('Unauthorized script withheld'),
      'script_changed' => $this->t('Authorized script changed'),
      'served_differs' => $this->t('Served script differs from disk'),
      'script_removed' => $this->t('Authorized script removed'),
      'script_fetch_failed' => $this->t('Script could not be downloaded'),
      'dynamic_inline_script' => $this->t('Inline scripts that differ per view'),
      'inline_handlers' => $this->t('Inline event handlers'),
      'unparsed_script' => $this->t('Script tag the inventory cannot read'),
      'initial_inventory' => $this->t('First inventory awaiting review'),
      'violation' => $this->t('Browser violation report'),
      'violation_flood' => $this->t('More violation reports than the allowance'),
      'content_unconfirmed' => $this->t('Content awaiting confirmation'),
      'dynamic_external_script' => $this->t('External scripts that differ per view'),
      'policy_altered' => $this->t('Policy altered on the way'),
      'pending_script_changed' => $this->t('Script awaiting review changed'),
      'page_check_incomplete' => $this->t('Payment form not checked'),
      'check_overdue' => $this->t('The scheduled check is overdue'),
      'settings_weakened' => $this->t('Protection weakened in the settings'),
      'settings_changed' => $this->t('Settings changed'),
      'baseline_unreviewed' => $this->t('Header baseline not reviewed'),
      'history_tampered' => $this->t('History chain broken'),
      default => $type,
    };
  }

  /**
   * Wraps a table in a region that scrolls sideways on its own.
   *
   * On a narrow screen the table scrolls inside the region instead of
   * widening the whole page, with a cue while more columns are off to the
   * right. The region is focusable and named after the table's caption, so
   * keyboard and screen reader users can scroll it too.
   *
   * @param array<string, mixed> $table
   *   A table render array with a caption.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function scrollable(array $table): array {
    // Every table on these screens takes the module's table styles.
    $table['#attributes']['class'] = array_values(array_unique(array_merge((array) ($table['#attributes']['class'] ?? []), ['cppi-table'])));
    return [
      // The shell holds the scroll cue, which must not scroll with the table.
      '#type' => 'container',
      '#attributes' => ['class' => ['cppi-scroll-shell']],
      '#attached' => ['library' => ['commerce_payment_page_integrity/admin']],
      'region' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['cppi-scroll'],
          'role' => 'region',
          'tabindex' => '0',
          'aria-label' => (string) ($table['#caption'] ?? $this->t('Table')),
        ],
        'table' => $table,
      ],
    ];
  }

  /**
   * Returns a render array naming the user who acted.
   *
   * @param int $uid
   *   The user ID, 0 for the system.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function user(int $uid): array {
    if ($uid <= 0) {
      return ['#markup' => $this->t('System')];
    }
    $account = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$account instanceof UserInterface) {
      return ['#markup' => $this->t('Deleted user @uid', ['@uid' => $uid])];
    }
    return [
      '#theme' => 'username',
      '#account' => $account,
      '#cache' => ['tags' => $account->getCacheTags()],
    ];
  }

  /**
   * Returns the label of a payment page.
   *
   * @param string|null $page_id
   *   The page ID.
   */
  public function page(?string $page_id): string {
    if ($page_id === NULL || $page_id === '') {
      return '';
    }
    if ($this->pageLabels === NULL) {
      $this->pageLabels = [];
      foreach ($this->pageResolver->all() as $page) {
        $this->pageLabels[$page->id] = $page->label;
      }
    }
    return $this->pageLabels[$page_id] ?? $page_id;
  }

  /**
   * Returns the label of a severity value.
   *
   * @param string $severity
   *   The severity value.
   */
  public function severity(string $severity): string|TranslatableMarkup {
    return AlertSeverity::tryFrom($severity)?->label() ?? $severity;
  }

  /**
   * Returns the label of an alert status.
   *
   * @param string $status
   *   The status.
   */
  public function alertStatus(string $status): TranslatableMarkup {
    return match ($status) {
      'open' => $this->t('Open'),
      'acknowledged' => $this->t('Acknowledged'),
      'resolved' => $this->t('Resolved'),
      default => $this->t('Unknown'),
    };
  }

  /**
   * Returns the label of a mode.
   *
   * @param string $mode
   *   The mode.
   */
  public function mode(string $mode): TranslatableMarkup {
    return match ($mode) {
      'report_only' => $this->t('Report-only'),
      'enforce' => $this->t('Enforced'),
      default => $this->t('Inventory only (no policy sent)'),
    };
  }

  /**
   * Returns the cache tags every admin screen depends on.
   *
   * @return list<string>
   *   Cache tags.
   */
  public function baseCacheTags(): array {
    return ['config:commerce_payment_page_integrity.settings'];
  }

}
