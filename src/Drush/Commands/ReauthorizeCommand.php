<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Drush\Commands;

use Drupal\commerce_payment_page_integrity\Inventory\LocalScriptHasher;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\Core\Session\AccountProxyInterface;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Re-authorizes the authorized local files a deployment changed.
 *
 * Browsers refuse an authorized local file whose content no longer matches
 * the hash that was authorized, so a deployment that changes one must
 * re-authorize it. The server cannot tell a deployment from tampering; this
 * command is how a deployment pipeline says "these changes are ours", with a
 * justification that goes into the history. Run it right after deploying,
 * before customers reach checkout.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Re-authorizes the authorized local payment page scripts whose files changed, as a deployment step.',
  aliases: ['ppi-reauthorize'],
)]
final class ReauthorizeCommand extends Command {

  use AutowireTrait;

  /**
   * The command name.
   */
  public const string NAME = 'payment-page-integrity:reauthorize';

  /**
   * Constructs a ReauthorizeCommand.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\LocalScriptHasher $hasher
   *   The local file hasher.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   */
  public function __construct(
    protected ScriptInventory $inventory,
    protected LocalScriptHasher $hasher,
    protected AccountProxyInterface $currentUser,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addOption('justification', NULL, InputOption::VALUE_REQUIRED, 'Why the files changed, for example the release they belong to. Recorded in the history.')
      ->addOption('dry-run', NULL, InputOption::VALUE_NONE, 'List the changed files without re-authorizing them.')
      ->addUsage('--justification="Release 2.4.1: payment module update"')
      ->addUsage('--dry-run')
      ->setHelp('Compares every authorized local file with the hash that was authorized and re-authorizes the ones that changed, recording the justification. External scripts are never re-authorized this way.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $dry_run = (bool) $input->getOption('dry-run');
    $justification = trim((string) $input->getOption('justification'));
    if (!$dry_run && mb_strlen($justification) < 10) {
      $this->errorOutput($output)->writeln('<error>Give a --justification of at least 10 characters, such as the release the changes belong to.</error>');
      return self::INVALID;
    }
    $changed = 0;
    $missing = 0;
    foreach ($this->inventory->list(['status' => ScriptStatus::Authorized->value, 'type' => ScriptType::File->value], NULL) as $record) {
      if ($record->monitoring !== 'hash' || $record->authorizedHash === NULL) {
        continue;
      }
      $hash = $this->hasher->hash($record->identifier);
      if ($hash === NULL) {
        $missing++;
        $output->writeln(sprintf('missing   %s', $record->identifier));
        continue;
      }
      if (hash_equals($record->authorizedHash, $hash)) {
        continue;
      }
      $changed++;
      $output->writeln(sprintf('%s %s', $dry_run ? 'changed  ' : 'reauthorized', $record->identifier));
      if (!$dry_run) {
        $options = ['content_hash' => $hash, 'via' => 'drush'];
        $this->inventory->authorize($record->id, $justification, $this->currentUser, $options);
      }
    }
    $output->writeln(sprintf('%d changed, %d missing.', $changed, $missing));
    return self::SUCCESS;
  }

  /**
   * Returns the stream for error messages.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The command output.
   */
  protected function errorOutput(OutputInterface $output): OutputInterface {
    return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
  }

}
