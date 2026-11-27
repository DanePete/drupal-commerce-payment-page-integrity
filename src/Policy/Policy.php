<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Policy;

/**
 * A Content-Security-Policy as an ordered set of directives.
 */
final class Policy {

  /**
   * Source lists keyed by directive name, in insertion order.
   *
   * @var array<string, list<string>>
   */
  private array $directives = [];

  /**
   * Constructs a Policy.
   *
   * @param bool $reportOnly
   *   TRUE for a policy delivered as Content-Security-Policy-Report-Only.
   */
  public function __construct(
    public readonly bool $reportOnly,
  ) {}

  /**
   * Sets a directive, replacing any value it had.
   *
   * @param string $name
   *   The directive name.
   * @param list<string> $sources
   *   The source expressions or tokens.
   */
  public function set(string $name, array $sources): self {
    $this->directives[$name] = array_values(array_unique(array_filter($sources, static fn (string $source): bool => $source !== '')));
    return $this;
  }

  /**
   * Whether the directive is set.
   *
   * @param string $name
   *   The directive name.
   */
  public function has(string $name): bool {
    return isset($this->directives[$name]);
  }

  /**
   * Returns the sources of a directive.
   *
   * @param string $name
   *   The directive name.
   *
   * @return list<string>
   *   The sources, or an empty list when the directive is not set.
   */
  public function get(string $name): array {
    return $this->directives[$name] ?? [];
  }

  /**
   * Returns every directive.
   *
   * @return array<string, list<string>>
   *   Source lists keyed by directive name.
   */
  public function directives(): array {
    return $this->directives;
  }

  /**
   * Returns the response header name that carries this policy.
   */
  public function headerName(): string {
    return $this->reportOnly ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy';
  }

  /**
   * Serializes the policy as a header value.
   */
  public function headerValue(): string {
    $parts = [];
    foreach ($this->directives as $name => $sources) {
      $parts[] = $sources ? $name . ' ' . implode(' ', $sources) : $name;
    }
    return implode('; ', $parts);
  }

}
