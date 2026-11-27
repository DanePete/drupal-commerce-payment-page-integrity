<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Page;

/**
 * A page whose scripts are inventoried, authorized and monitored.
 *
 * In this module that is a PCI DSS payment page, but nothing in the engine
 * depends on payments: a page provider decides which pages are sensitive
 * (checkout steps, a patient portal form, a page under a data sovereignty
 * policy) and the engine treats them all alike.
 */
final class SensitivePage {

  /**
   * Constructs a SensitivePage.
   *
   * @param string $id
   *   The page ID: lowercase letters, digits, "_" and ".", at most 128
   *   characters, unique across providers. It appears in URL paths.
   * @param string $label
   *   A plain-text label.
   * @param string $routeName
   *   The route that serves the page.
   * @param array<string, string> $routeParameters
   *   Route parameters that identify the page, for example a checkout step.
   * @param list<string> $requiredParameters
   *   Further route parameters the scheduled check must supply.
   * @param bool $probeable
   *   Whether the scheduled check may request the page.
   * @param string $probeNote
   *   Why it may not, when it may not.
   * @param string $provider
   *   The ID of the provider that defined the page.
   */
  public function __construct(
    public readonly string $id,
    public readonly string $label,
    public readonly string $routeName,
    public readonly array $routeParameters = [],
    public readonly array $requiredParameters = [],
    public readonly bool $probeable = TRUE,
    public readonly string $probeNote = '',
    public readonly string $provider = '',
  ) {
    if (!preg_match('/^[a-z0-9_.]{1,128}$/', $id)) {
      throw new \InvalidArgumentException(sprintf('Invalid sensitive page ID "%s".', $id));
    }
  }

  /**
   * Returns a copy that the scheduled check may not request.
   *
   * @param string $note
   *   Why.
   */
  public function withoutProbe(string $note): self {
    return new self($this->id, $this->label, $this->routeName, $this->routeParameters, $this->requiredParameters, FALSE, $note, $this->provider);
  }

}
