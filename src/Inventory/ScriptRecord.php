<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Inventory;

use Drupal\Component\Serialization\Json;

/**
 * One inventory item as stored.
 */
final class ScriptRecord {

  /**
   * Constructs a ScriptRecord.
   *
   * @param int $id
   *   The item ID.
   * @param string $key
   *   The inventory key.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptType $type
   *   The kind of script.
   * @param string $identifier
   *   The path, URL or inline content hash.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptStatus $status
   *   The authorization state.
   * @param string|null $currentHash
   *   The hash last observed, if the content has been seen.
   * @param string|null $authorizedHash
   *   The hash the authorization covers, or NULL when the authorization covers
   *   the source rather than one version of its content.
   * @param string|null $sriHash
   *   For an external script, the integrity value pinned in the page.
   * @param string $monitoring
   *   Either "hash", to alert when the content changes, or "origin", when
   *   only the source is monitored (scripts the vendor updates in place).
   * @param string $justification
   *   The written business or technical justification.
   * @param int $authorizedBy
   *   The user who last decided, 0 when undecided.
   * @param int $authorizedAt
   *   When that decision was made.
   * @param int $firstSeen
   *   When the script was first seen.
   * @param int $lastSeen
   *   When the script was last seen.
   * @param string $discoveredVia
   *   One of "live", "probe", "ajax" or "manual".
   * @param list<string> $libraries
   *   Drupal libraries that declare the file.
   * @param string $excerpt
   *   For an inline script, a redacted excerpt.
   */
  public function __construct(
    public readonly int $id,
    public readonly string $key,
    public readonly ScriptType $type,
    public readonly string $identifier,
    public readonly ScriptStatus $status,
    public readonly ?string $currentHash,
    public readonly ?string $authorizedHash,
    public readonly ?string $sriHash,
    public readonly string $monitoring,
    public readonly string $justification,
    public readonly int $authorizedBy,
    public readonly int $authorizedAt,
    public readonly int $firstSeen,
    public readonly int $lastSeen,
    public readonly string $discoveredVia,
    public readonly array $libraries,
    public readonly string $excerpt,
  ) {}

  /**
   * Builds a record from a database row.
   *
   * @param array<string, mixed> $row
   *   The row from the cppi_script table.
   */
  public static function fromRow(array $row): self {
    $libraries = Json::decode((string) ($row['libraries'] ?? '')) ?: [];
    return new self(
      (int) $row['id'],
      (string) $row['script_key'],
      ScriptType::from((string) $row['type']),
      (string) $row['identifier'],
      ScriptStatus::from((string) $row['status']),
      isset($row['current_hash']) && $row['current_hash'] !== '' ? (string) $row['current_hash'] : NULL,
      isset($row['authorized_hash']) && $row['authorized_hash'] !== '' ? (string) $row['authorized_hash'] : NULL,
      isset($row['sri_hash']) && $row['sri_hash'] !== '' ? (string) $row['sri_hash'] : NULL,
      (string) ($row['monitoring'] ?? 'hash'),
      (string) ($row['justification'] ?? ''),
      (int) ($row['authorized_by'] ?? 0),
      (int) ($row['authorized_at'] ?? 0),
      (int) $row['first_seen'],
      (int) $row['last_seen'],
      (string) ($row['discovered_via'] ?? ''),
      array_values(array_map('strval', (array) $libraries)),
      (string) ($row['excerpt'] ?? ''),
    );
  }

  /**
   * Whether the content differs from the version that was authorized.
   */
  public function isChanged(): bool {
    return $this->status === ScriptStatus::Authorized
      && $this->monitoring === 'hash'
      && $this->authorizedHash !== NULL
      && $this->currentHash !== NULL
      && !hash_equals($this->authorizedHash, $this->currentHash);
  }

  /**
   * Whether the content of an item authorized by address awaits confirmation.
   *
   * An external script authorized before its content was downloaded is not
   * bound to the first version that arrives; a person confirms it.
   */
  public function needsConfirmation(): bool {
    return $this->status === ScriptStatus::Authorized
      && $this->monitoring === 'hash'
      && $this->authorizedHash === NULL
      && $this->currentHash !== NULL;
  }

  /**
   * Returns a label short enough for an email subject or a page title.
   *
   * Long paths and URLs keep their host and last segments, which identify
   * the script; the full identifier is in the alert's details.
   */
  public function shortLabel(): string {
    $label = $this->label();
    if (mb_strlen($label) <= 60) {
      return $label;
    }
    $segments = explode('/', $label);
    $tail = implode('/', array_slice($segments, -2));
    $head = $this->type === ScriptType::External ? implode('/', array_slice($segments, 0, 3)) . '/' : '';
    return $head . '…/' . mb_substr($tail, -50);
  }

  /**
   * Returns a label for listings and messages.
   */
  public function label(): string {
    if ($this->type === ScriptType::Inline) {
      return 'inline ' . substr($this->identifier, 0, 22) . '…';
    }
    return $this->identifier;
  }

}
