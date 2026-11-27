<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Policy;

use Drupal\commerce_payment_page_integrity\Inventory\LocalScriptHasher;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Decides, script by script, what a payment page lets the browser run.
 *
 * The decision drives the nonce (authorized scripts get it, others do not),
 * the integrity attribute, and server-side refusal of AJAX assets. It reads
 * the cached authorization map, so a page view costs no queries.
 */
class ScriptAuthorizer {

  /**
   * Constructs a ScriptAuthorizer.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory $inventory
   *   The inventory.
   * @param \Drupal\commerce_payment_page_integrity\Inventory\LocalScriptHasher $hasher
   *   The local file hasher.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   */
  public function __construct(
    protected ScriptInventory $inventory,
    protected LocalScriptHasher $hasher,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Decides for one script.
   *
   * @param \Drupal\commerce_payment_page_integrity\Inventory\ObservedScript $script
   *   The script as the page references it.
   *
   * @return array{allowed: bool, integrity: string|null, crossorigin: bool, hash: string|null}
   *   Whether it is authorized, the integrity value to add (if any), whether
   *   a crossorigin attribute is needed for it, and the local file's hash.
   */
  public function decide(ObservedScript $script): array {
    $settings = $this->configFactory->get('commerce_payment_page_integrity.settings');
    $map = $this->inventory->authorizationMap();
    $pattern = $script->patternKey();
    $entry = $map[$script->key()] ?? ($pattern !== NULL ? $map[$pattern] ?? NULL : NULL);
    $decision = ['allowed' => FALSE, 'integrity' => NULL, 'crossorigin' => FALSE, 'hash' => NULL];

    if ($script->type === ScriptType::File) {
      $hash = $this->hasher->hash($script->identifier);
      $decision['hash'] = $hash;
      if ($entry !== NULL) {
        $authorized = $entry['authorized_hash'];
        $unchanged = $authorized === NULL || ($hash !== NULL && hash_equals($authorized, $hash));
        $decision['allowed'] = $unchanged || $settings->get('policy.changed_script_action') === 'allow';
        // The integrity value is the content that was authorized, never the
        // file as it is now: a file modified after authorization, on this
        // server or on its way to the browser, is refused by the browser. It
        // is given even to a file that is not allowed to run, so that a policy
        // that only reports (or none) still cannot be made to run modified
        // bytes. A file authorized with no content on record gets none: the
        // only hash left to give would be the one of the file as it is now.
        if ($authorized !== NULL && $settings->get('policy.local_sri')) {
          $decision['integrity'] = $authorized;
        }
      }
      return $decision;
    }

    if ($entry !== NULL) {
      $decision['allowed'] = TRUE;
      if ($script->type === ScriptType::External && $entry['sri_hash'] !== NULL) {
        // A pinned external script is fetched in CORS mode so the browser can
        // verify it; the vendor must send Access-Control-Allow-Origin.
        $decision['integrity'] = $entry['sri_hash'];
        $decision['crossorigin'] = TRUE;
      }
    }
    return $decision;
  }

}
