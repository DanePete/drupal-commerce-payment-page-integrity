<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Report;

use Drupal\commerce_payment_page_integrity\Privacy\Redactor;

/**
 * Parses Content-Security-Policy violation reports defensively.
 *
 * Accepts both delivery formats browsers use today: the legacy report-uri
 * body (application/csp-report, a single {"csp-report": {...}} object) and
 * the Reporting API (application/reports+json, an array of reports whose
 * "csp-violation" entries carry a CSPViolationReportBody). Anything else, any
 * structure that does not match, and any report about a document on another
 * host, is refused or skipped. Nothing is passed through unbounded.
 *
 * @see https://www.w3.org/TR/CSP3/#deprecated-serialize-violation
 * @see https://www.w3.org/TR/CSP3/#reporting
 * @see https://w3c.github.io/reporting/#media-type
 */
final class ViolationReportParser {

  /**
   * The most reports read from one request.
   */
  public const int MAX_REPORTS = 50;

  /**
   * Media types accepted, without parameters.
   */
  public const array CONTENT_TYPES = [
    'application/csp-report',
    'application/json',
    'application/reports+json',
  ];

  /**
   * Values a browser reports instead of a URL for the blocked resource.
   */
  private const array BLOCKED_KEYWORDS = [
    'inline',
    'eval',
    'wasm-eval',
    'trusted-types-policy',
    'trusted-types-sink',
  ];

  /**
   * Nesting depth enough for either format and no more.
   */
  private const int JSON_DEPTH = 6;

  /**
   * Parses a request body.
   *
   * @param string $body
   *   The raw request body, already size-capped by the caller.
   * @param string $content_type
   *   The Content-Type request header.
   * @param string $expected_host
   *   The host this site answered on; reports about other hosts are skipped.
   *
   * @return array{reports: list<\Drupal\commerce_payment_page_integrity\Report\ViolationReport>, skipped: int}
   *   The usable reports, and how many entries were skipped.
   *
   * @throws \Drupal\commerce_payment_page_integrity\Report\InvalidReportException
   *   When the media type or the body is not a violation report at all.
   */
  public function parse(string $body, string $content_type, string $expected_host): array {
    $media_type = self::mediaType($content_type);
    if (!in_array($media_type, self::CONTENT_TYPES, TRUE)) {
      throw new InvalidReportException('Unsupported media type.', 415);
    }
    try {
      $data = json_decode($body, TRUE, self::JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
    catch (\JsonException) {
      throw new InvalidReportException('The body is not valid JSON.', 400);
    }
    if (!is_array($data)) {
      throw new InvalidReportException('The body is not a report.', 400);
    }

    $entries = [];
    if (array_is_list($data)) {
      // The Reporting API format: a list of reports of any type.
      foreach ($data as $report) {
        if (is_array($report) && ($report['type'] ?? NULL) === 'csp-violation' && is_array($report['body'] ?? NULL)) {
          $entries[] = self::fromReportingApi($report['body'], is_string($report['url'] ?? NULL) ? $report['url'] : '');
        }
        else {
          $entries[] = NULL;
        }
        if (count($entries) >= self::MAX_REPORTS) {
          break;
        }
      }
    }
    elseif (isset($data['csp-report']) && is_array($data['csp-report'])) {
      $entries[] = self::fromLegacy($data['csp-report']);
    }
    else {
      throw new InvalidReportException('The body is not a report.', 400);
    }

    $reports = [];
    $skipped = 0;
    foreach ($entries as $entry) {
      $report = $entry ? self::build($entry, $expected_host) : NULL;
      if ($report) {
        $reports[] = $report;
      }
      else {
        $skipped++;
      }
    }
    return ['reports' => $reports, 'skipped' => $skipped];
  }

  /**
   * Returns the lowercased media type without parameters.
   *
   * @param string $content_type
   *   The header value.
   */
  public static function mediaType(string $content_type): string {
    return strtolower(trim(explode(';', $content_type, 2)[0]));
  }

  /**
   * Maps a Reporting API CSPViolationReportBody to common field names.
   *
   * @param array<mixed> $body
   *   The report body.
   * @param string $url
   *   The report's url member, the document URL.
   *
   * @return array<string, mixed>
   *   The fields.
   */
  private static function fromReportingApi(array $body, string $url): array {
    return [
      'document' => $body['documentURL'] ?? $url,
      'directive' => $body['effectiveDirective'] ?? NULL,
      'blocked' => $body['blockedURL'] ?? NULL,
      'source' => $body['sourceFile'] ?? NULL,
      'line' => $body['lineNumber'] ?? NULL,
      'column' => $body['columnNumber'] ?? NULL,
      'disposition' => $body['disposition'] ?? NULL,
      'sample' => $body['sample'] ?? NULL,
    ];
  }

  /**
   * Maps a legacy csp-report object to common field names.
   *
   * @param array<mixed> $body
   *   The csp-report member.
   *
   * @return array<string, mixed>
   *   The fields.
   */
  private static function fromLegacy(array $body): array {
    $directive = $body['effective-directive'] ?? NULL;
    if (!is_string($directive) && is_string($body['violated-directive'] ?? NULL)) {
      // Older browsers send only the violated directive, with its sources.
      $directive = explode(' ', trim($body['violated-directive']), 2)[0];
    }
    return [
      'document' => $body['document-uri'] ?? NULL,
      'directive' => $directive,
      'blocked' => $body['blocked-uri'] ?? NULL,
      'source' => $body['source-file'] ?? NULL,
      'line' => $body['line-number'] ?? NULL,
      'column' => $body['column-number'] ?? NULL,
      'disposition' => $body['disposition'] ?? NULL,
      'sample' => $body['script-sample'] ?? NULL,
    ];
  }

  /**
   * Validates and normalizes one report.
   *
   * @param array<string, mixed> $fields
   *   The fields from fromLegacy() or fromReportingApi().
   * @param string $expected_host
   *   The host this site answered on.
   */
  private static function build(array $fields, string $expected_host): ?ViolationReport {
    $document = is_string($fields['document']) ? $fields['document'] : '';
    $document_parts = parse_url($document);
    if (!$document_parts || empty($document_parts['host']) || strcasecmp($document_parts['host'], $expected_host) !== 0) {
      return NULL;
    }
    $directive = is_string($fields['directive']) ? strtolower(trim($fields['directive'])) : '';
    if (!preg_match('/^[a-z][a-z0-9\-]{1,39}$/', $directive)) {
      return NULL;
    }

    $disposition = is_string($fields['disposition']) && $fields['disposition'] === 'report' ? 'report' : 'enforce';

    return new ViolationReport(
      $directive,
      self::blocked($fields['blocked']),
      is_string($fields['source']) && $fields['source'] !== '' ? (Redactor::url($fields['source']) ?? 'unknown') : '',
      self::number($fields['line']),
      self::number($fields['column']),
      $disposition,
      is_string($fields['sample']) ? Redactor::text($fields['sample'], 80) : '',
      Redactor::text($document_parts['path'] ?? '/', 512),
    );
  }

  /**
   * Normalizes the blocked resource.
   *
   * @param mixed $value
   *   The reported value.
   */
  private static function blocked(mixed $value): string {
    if (!is_string($value) || trim($value) === '') {
      return 'unknown';
    }
    $value = trim($value);
    if (in_array(strtolower($value), self::BLOCKED_KEYWORDS, TRUE)) {
      return strtolower($value);
    }
    return Redactor::url($value) ?? 'unknown';
  }

  /**
   * Bounds a line or column number.
   *
   * @param mixed $value
   *   The reported value.
   */
  private static function number(mixed $value): int {
    if (is_int($value) || (is_string($value) && ctype_digit($value))) {
      return max(0, min((int) $value, 10000000));
    }
    return 0;
  }

}
