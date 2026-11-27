<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Controller;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Export\CsvWriter;
use Drupal\commerce_payment_page_integrity\Export\EvidenceExporter;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The evidence export: what an assessor downloads.
 */
class ExportController extends ControllerBase {

  use AutowireTrait;

  /**
   * Constructs an ExportController.
   *
   * @param \Drupal\commerce_payment_page_integrity\Export\EvidenceExporter $exporter
   *   The evidence exporter.
   * @param \Drupal\commerce_payment_page_integrity\History\EventLog $eventLog
   *   The change history.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected EvidenceExporter $exporter,
    protected EventLog $eventLog,
    protected TimeInterface $time,
    protected AdminFormatter $formatter,
  ) {}

  /**
   * Lists the downloads.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function page(): array {
    $descriptions = [
      'inventory' => $this->t('Every script seen on a payment page: source, hashes, first and last seen, pages, status, the written justification, and who decided and when (6.4.3).'),
      'history' => $this->t('Every discovery, content change, decision, baseline change, alert response and check run, with the acting user and time.'),
      'alerts' => $this->t('Alerts raised by the change and tamper detection, with the responses recorded (11.6.1, 12.10.5).'),
      'violations' => $this->t('Policy violations reported by browsers, aggregated, without query strings or card-number-like data.'),
      'pages' => $this->t('The monitored payment pages, their accepted security header baselines and their last check results.'),
    ];
    $rows = [];
    foreach (EvidenceExporter::DATASETS as $dataset) {
      $rows[] = [
        $dataset,
        $descriptions[$dataset],
        ['data' => $this->links($dataset, ['csv', 'json'])],
      ];
    }
    $rows[] = [
      'all',
      $this->t('All of the above plus the settings in force, in one JSON document.'),
      ['data' => $this->links('all', ['json'])],
    ];
    return [
      'intro' => [
        '#markup' => '<p>' . $this->t('Downloads are generated when requested and include everything currently stored. Times are UTC (ISO 8601). Downloading is recorded in the change history.') . '</p>',
      ],
      'table' => $this->formatter->scrollable([
        '#type' => 'table',
        '#caption' => $this->t('Evidence downloads'),
        '#header' => [$this->t('Dataset'), $this->t('Contents'), $this->t('Download')],
        '#rows' => $rows,
      ]),
    ];
  }

  /**
   * Streams one dataset.
   *
   * @param string $dataset
   *   The dataset, or "all".
   * @param string $format
   *   Either "csv" or "json".
   */
  public function download(string $dataset, string $format): StreamedResponse {
    if (($dataset === 'all' && $format !== 'json') || ($dataset !== 'all' && !in_array($dataset, EvidenceExporter::DATASETS, TRUE)) || !in_array($format, [
      'csv',
      'json',
    ], TRUE)) {
      throw new NotFoundHttpException();
    }
    $this->eventLog->log('evidence_exported', $this->t('The @dataset evidence was exported as @format.', [
      '@dataset' => $dataset,
      '@format' => strtoupper($format),
    ]), ['uid' => (int) $this->currentUser()->id()]);
    $filename = sprintf('payment-page-integrity-%s-%s.%s', $dataset, gmdate('Ymd-His', $this->time->getCurrentTime()), $format);
    $exporter = $this->exporter;
    $response = new StreamedResponse(static function () use ($exporter, $dataset, $format): void {
      $out = fopen('php://output', 'w');
      if ($out === FALSE) {
        return;
      }
      if ($format === 'csv') {
        CsvWriter::writeRow($out, $exporter->columns($dataset));
        foreach ($exporter->rows($dataset) as $row) {
          CsvWriter::writeRow($out, array_values($row));
        }
      }
      else {
        $datasets = $dataset === 'all' ? EvidenceExporter::DATASETS : [$dataset];
        fwrite($out, '{"context":' . json_encode($exporter->context(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        foreach ($datasets as $name) {
          fwrite($out, ',"' . $name . '":[');
          $first = TRUE;
          foreach ($exporter->rows($name) as $row) {
            fwrite($out, ($first ? '' : ',') . json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            $first = FALSE;
          }
          fwrite($out, ']');
        }
        fwrite($out, '}');
      }
      fclose($out);
    });
    $response->headers->set('Content-Type', $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/json');
    $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
    $response->headers->set('Cache-Control', 'no-store, private');
    $response->headers->set('X-Content-Type-Options', 'nosniff');
    return $response;
  }

  /**
   * Builds download links.
   *
   * @param string $dataset
   *   The dataset.
   * @param list<string> $formats
   *   The formats.
   *
   * @return array<int, array<string, mixed>>
   *   Render arrays.
   */
  protected function links(string $dataset, array $formats): array {
    $links = [];
    foreach ($formats as $format) {
      $links[] = [
        '#type' => 'link',
        '#title' => $this->t('@format<span class="visually-hidden"> of @dataset</span>', [
          '@format' => strtoupper($format),
          '@dataset' => $dataset,
        ]),
        '#url' => Url::fromRoute('commerce_payment_page_integrity.export_download', [
          'dataset' => $dataset,
          'format' => $format,
        ]),
        '#suffix' => ' ',
      ];
    }
    return $links;
  }

}
