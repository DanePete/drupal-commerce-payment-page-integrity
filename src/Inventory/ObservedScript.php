<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

/**
 * A script seen on a payment page, before it is matched to the inventory.
 */
final class ObservedScript {

  /**
   * Constructs an ObservedScript.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptType $type
   *   The kind of script.
   * @param string $identifier
   *   The path for a local file, the URL for an external script, or the
   *   content hash for an inline script.
   * @param string|null $hash
   *   The SRI-format hash of the content as observed, or NULL when the content
   *   was not available (an external script seen only in the page markup).
   * @param string|null $excerpt
   *   For an inline script, a redacted excerpt for the reviewer.
   * @param string|null $url
   *   The URL the page referenced, as written in the page.
   */
  public function __construct(
    public readonly ScriptType $type,
    public readonly string $identifier,
    public readonly ?string $hash = NULL,
    public readonly ?string $excerpt = NULL,
    public readonly ?string $url = NULL,
  ) {}

  /**
   * Returns the inventory key for this script.
   */
  public function key(): string {
    return self::keyFor($this->type, $this->identifier);
  }

  /**
   * Returns a copy carrying the given content hash.
   *
   * @param string|null $hash
   *   The SRI-format hash.
   */
  public function withHash(?string $hash): self {
    return new self($this->type, $this->identifier, $hash, $this->excerpt, $this->url);
  }

  /**
   * Computes the inventory key for a script type and identifier.
   *
   * Identifiers can be long URLs, so the key is a fixed-length digest that
   * fits a unique index on every database Drupal supports.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptType $type
   *   The kind of script.
   * @param string $identifier
   *   The identifier.
   */
  public static function keyFor(ScriptType $type, string $identifier): string {
    return hash('sha256', $type->value . "\0" . $identifier);
  }

  /**
   * Returns the key of an "any query string" authorization covering this URL.
   *
   * A vendor URL that carries a per-request value (a cache buster, a session
   * parameter) is authorized once for all its query strings, under the URL
   * without its query followed by "?*".
   *
   * @return string|null
   *   The key, or NULL when this is not an external URL with a query string.
   */
  public function patternKey(): ?string {
    if ($this->type !== ScriptType::External || !str_contains($this->identifier, '?')) {
      return NULL;
    }
    return self::keyFor(ScriptType::External, self::pattern($this->identifier));
  }

  /**
   * Returns the "any query string" identifier for an external URL.
   *
   * @param string $url
   *   The URL.
   */
  public static function pattern(string $url): string {
    return strtok($url, '?') . '?*';
  }

}
