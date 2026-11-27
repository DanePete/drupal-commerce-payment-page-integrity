<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Uninstall;

use Drupal\commerce_payment_page_integrity\Database\Query;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleUninstallValidatorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Refuses to uninstall before the evidence has been exported.
 *
 * Uninstalling drops the inventory, the change history and the alerts with
 * their responses: the PCI DSS evidence of at least the last twelve months.
 * The module can only be uninstalled within a week of an export.
 */
class EvidenceUninstallValidator implements ModuleUninstallValidatorInterface {

  use StringTranslationTrait;

  /**
   * How long an export counts as recent, in seconds.
   */
  public const int RECENT = 604800;

  /**
   * Constructs an EvidenceUninstallValidator.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database connection.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\StringTranslation\TranslationInterface $stringTranslation
   *   The string translation service.
   */
  public function __construct(
    protected Connection $database,
    protected TimeInterface $time,
    TranslationInterface $stringTranslation,
  ) {
    $this->stringTranslation = $stringTranslation;
  }

  /**
   * {@inheritdoc}
   *
   * @return list<string>
   *   Reasons not to uninstall.
   */
  public function validate($module) {
    if ($module !== 'commerce_payment_page_integrity' || !$this->database->schema()->tableExists('cppi_event')) {
      return [];
    }
    $history = (int) Query::run($this->database->select('cppi_event', 'e')->countQuery())->fetchField();
    if ($history === 0) {
      return [];
    }
    $exported = (int) Query::run($this->database->select('cppi_event', 'e')
      ->condition('e.type', 'evidence_exported')
      ->condition('e.created', $this->time->getCurrentTime() - self::RECENT, '>=')
      ->countQuery()
      )
      ->fetchField();
    if ($exported > 0) {
      return [];
    }
    // Plain text: core's uninstall page escapes a reason that is a string.
    return [
      (string) $this->t('Uninstalling deletes the payment page script inventory, its change history and the alerts with their responses, which are PCI DSS evidence. Export them first (Payment page integrity, Export tab, or "drush payment-page-integrity:export"); uninstalling is possible for a week after an export.'),
    ];
  }

}
