<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Report;

/**
 * One Content-Security-Policy violation, already validated and redacted.
 *
 * Every property comes from an unauthenticated request. The parser bounds and
 * redacts them, but they remain untrusted: display them escaped, never use
 * them to make decisions about other visitors.
 */
final class ViolationReport {

  /**
   * Constructs a ViolationReport.
   *
   * @param string $directive
   *   The effective directive, such as "script-src-elem".
   * @param string $blocked
   *   The blocked resource: a keyword such as "inline" or "eval", a scheme, or
   *   a URL reduced to scheme, host, port and path.
   * @param string $sourceFile
   *   The script that caused the violation, reduced like $blocked, or ''.
   * @param int $line
   *   The line number, or 0.
   * @param int $column
   *   The column number, or 0.
   * @param string $disposition
   *   Either "enforce" or "report".
   * @param string $sample
   *   The redacted script sample, or ''.
   * @param string $documentPath
   *   The path of the page that sent the report, without query string.
   */
  public function __construct(
    public readonly string $directive,
    public readonly string $blocked,
    public readonly string $sourceFile,
    public readonly int $line,
    public readonly int $column,
    public readonly string $disposition,
    public readonly string $sample,
    public readonly string $documentPath,
  ) {}

  /**
   * Returns the key under which identical reports are aggregated.
   *
   * Reports of the same directive, blocked resource, source and disposition
   * are one kind, whatever their sample or line says: those vary between
   * browsers and would let one sender turn a single kind into many.
   *
   * @param string $page_id
   *   The payment page the report was signed for.
   */
  public function aggregateKey(string $page_id): string {
    return hash('sha256', implode("\0", [
      $page_id,
      $this->directive,
      $this->blocked,
      $this->sourceFile,
      $this->disposition,
    ]));
  }

  /**
   * Returns a copy with the blocked resource and source replaced.
   *
   * @param string $blocked
   *   The blocked resource.
   * @param string $source_file
   *   The source file.
   */
  public function withResources(string $blocked, string $source_file): self {
    return new self($this->directive, $blocked, $source_file, $this->line, $this->column, $this->disposition, $this->sample, $this->documentPath);
  }

  /**
   * Whether the violation is about a script.
   */
  public function isScript(): bool {
    $script_directives = [
      'script-src',
      'script-src-elem',
      'script-src-attr',
      'worker-src',
      'require-trusted-types-for',
      'trusted-types',
    ];
    return in_array($this->directive, $script_directives, TRUE);
  }

  /**
   * Returns the origin, or the keyword, of the blocked resource.
   *
   * Alerts are grouped by it, so that one sender cannot raise an alert per
   * made-up path.
   */
  public function blockedOrigin(): string {
    $parts = parse_url($this->blocked);
    if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
      return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
    return $this->blocked;
  }

}
