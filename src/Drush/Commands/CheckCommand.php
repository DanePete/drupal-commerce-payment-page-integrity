<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Drush\Commands;

use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs the payment page change and tamper check.
 *
 * Exits non-zero when the check finds something (or fails, or never as
 * chosen), so a deploy pipeline can run it right after a release.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Runs the payment page change and tamper check (PCI DSS 11.6.1) now.',
  aliases: ['ppi-check'],
)]
final class CheckCommand extends Command {

  use AutowireTrait;

  /**
   * The command name.
   */
  public const string NAME = 'payment-page-integrity:check';

  /**
   * Constructs a CheckCommand.
   *
   * @param \Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck $check
   *   The scheduled check.
   */
  public function __construct(
    protected IntegrityCheck $check,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addOption('fail-on', NULL, InputOption::VALUE_REQUIRED, 'Exit non-zero on "findings" (also on failure), "failure" only, or "never".', 'findings')
      ->addUsage('--uri=https://shop.example.test')
      ->addUsage('--fail-on=failure')
      ->setHelp('Requests every payment page over HTTP as the probe account, compares headers and scripts with the authorized baseline and raises alerts. Set the storefront base URL in the settings, or pass --uri.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $fail_on = (string) $input->getOption('fail-on');
    if (!in_array($fail_on, ['findings', 'failure', 'never'], TRUE)) {
      $this->errorOutput($output)->writeln('<error>--fail-on must be findings, failure or never.</error>');
      return self::INVALID;
    }
    $summary = $this->check->run('drush');
    $output->writeln(sprintf('%s: %s', strtoupper((string) $summary['status']), StoredMessage::text($summary['message_template'] ?? NULL, (string) $summary['message'])));
    if ($fail_on === 'never' || $summary['status'] === 'ok') {
      return self::SUCCESS;
    }
    // A page the check saw only in part is not a pass, whatever --fail-on
    // says: some of what customers get went unchecked.
    if (in_array($summary['status'], ['skipped', 'failed', 'incomplete'], TRUE)) {
      return self::FAILURE;
    }
    return $fail_on === 'findings' ? self::FAILURE : self::SUCCESS;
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
