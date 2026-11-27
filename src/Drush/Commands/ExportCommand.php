<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Drush\Commands;

use Drupal\commerce_payment_page_integrity\Export\CsvWriter;
use Drupal\commerce_payment_page_integrity\Export\EvidenceExporter;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes the assessor evidence to standard output.
 */
#[AsCommand(
  name: self::NAME,
  description: 'Exports payment page integrity evidence (inventory, history, alerts, violations, pages) as CSV or JSON.',
  aliases: ['ppi-export'],
)]
final class ExportCommand extends Command {

  use AutowireTrait;

  /**
   * The command name.
   */
  public const string NAME = 'payment-page-integrity:export';

  /**
   * Constructs an ExportCommand.
   *
   * @param \Drupal\commerce_payment_page_integrity\Export\EvidenceExporter $exporter
   *   The evidence exporter.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history, which records the export.
   */
  public function __construct(
    protected EvidenceExporter $exporter,
    protected EventLog $eventLog,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addArgument('dataset', InputArgument::OPTIONAL, 'One of: all, ' . implode(', ', EvidenceExporter::DATASETS) . '.', 'all')
      ->addOption('format', NULL, InputOption::VALUE_REQUIRED, '"json" or "csv" (csv needs a single dataset).', 'json')
      ->addUsage('inventory --format=csv > inventory.csv')
      ->addUsage('all > evidence.json');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $dataset = (string) $input->getArgument('dataset');
    $format = (string) $input->getOption('format');
    if (($dataset !== 'all' && !in_array($dataset, EvidenceExporter::DATASETS, TRUE)) || !in_array($format, [
      'json',
      'csv',
    ], TRUE) || ($dataset === 'all' && $format === 'csv')) {
      $this->errorOutput($output)->writeln('<error>Choose a dataset (all, ' . implode(', ', EvidenceExporter::DATASETS) . ') and a format (json, or csv for a single dataset).</error>');
      return self::INVALID;
    }
    $this->eventLog->log('evidence_exported', new TranslatableMarkup('The @dataset evidence was exported as @format with Drush.', [
      '@dataset' => $dataset,
      '@format' => strtoupper($format),
    ]), ['data' => ['via' => 'drush']]);
    if ($format === 'csv') {
      $handle = fopen('php://temp', 'r+');
      if ($handle === FALSE) {
        return self::FAILURE;
      }
      CsvWriter::writeRow($handle, $this->exporter->columns($dataset));
      foreach ($this->exporter->rows($dataset) as $row) {
        CsvWriter::writeRow($handle, array_values($row));
        if (ftell($handle) > 1048576) {
          rewind($handle);
          $output->write((string) stream_get_contents($handle));
          ftruncate($handle, 0);
          rewind($handle);
        }
      }
      rewind($handle);
      $output->write((string) stream_get_contents($handle));
      fclose($handle);
      return self::SUCCESS;
    }
    $data = ['context' => $this->exporter->context()];
    foreach ($dataset === 'all' ? EvidenceExporter::DATASETS : [$dataset] as $name) {
      $data[$name] = iterator_to_array($this->exporter->rows($name), FALSE);
    }
    $output->writeln((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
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
