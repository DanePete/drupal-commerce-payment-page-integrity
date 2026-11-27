<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Drush\Commands;

use Drupal\commerce_payment_page_integrity\Alert\AlertManager;
use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints the payment page integrity status.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Shows the payment page policy mode, inventory, unresolved alerts and last check.',
  aliases: ['ppi-status'],
)]
final class StatusCommand extends Command {

  use AutowireTrait;

  /**
   * The command name.
   */
  public const string NAME = 'payment-page-integrity:status';

  /**
   * Constructs a StatusCommand.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Alert\AlertManager $alertManager
   *   The alert manager.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
    protected ScriptInventory $inventory,
    protected AlertManager $alertManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('format', NULL, InputOption::VALUE_REQUIRED, '"table" or "json".', 'table');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $last = $this->state->get(IntegrityCheck::STATE_LAST);
    $status = [
      'mode' => (string) $settings->get('mode'),
      'scripts' => $this->inventory->counts(),
      'unresolved_alerts' => $this->alertManager->countUnresolved(),
      'check_enabled' => (bool) $settings->get('monitor.enabled'),
      'check_interval_seconds' => (int) $settings->get('monitor.interval'),
      'last_check' => is_array($last) ? $last : NULL,
      'last_successful_check' => (int) $this->state->get(IntegrityCheck::STATE_LAST_SUCCESS, 0) ?: NULL,
    ];
    if ($input->getOption('format') === 'json') {
      $output->writeln((string) json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
      return self::SUCCESS;
    }
    $table = new Table($output);
    $table->setHeaders(['Item', 'Value']);
    $table->addRow(['Policy mode', $status['mode']]);
    foreach ($status['scripts'] as $key => $count) {
      $table->addRow(['Scripts: ' . $key, (string) $count]);
    }
    foreach ($status['unresolved_alerts'] as $severity => $count) {
      $table->addRow(['Unresolved alerts: ' . $severity, (string) $count]);
    }
    $table->addRow([
      'Check',
      $status['check_enabled'] ? 'every ' . $status['check_interval_seconds'] . ' s' : 'disabled',
    ]);
    $table->addRow([
      'Last check',
      is_array($last) ? gmdate('Y-m-d H:i', (int) $last['started']) . ' UTC: ' . $last['status'] . ', ' . StoredMessage::text($last['message_template'] ?? NULL, (string) $last['message']) : 'never',
    ]);
    $table->render();
    return self::SUCCESS;
  }

}
