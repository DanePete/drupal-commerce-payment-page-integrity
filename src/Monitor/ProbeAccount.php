<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Monitor;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\Core\State\StateInterface;
use Drupal\user\UserInterface;

/**
 * The customer account the scheduled check signs in as.
 *
 * Checkout pages only render for a customer with a cart, so the check needs
 * an account of its own. The account has no roles beyond "authenticated", a
 * random password nobody knows, and can only be used through a probe token
 * on a payment page (see ProbeAuthenticationProvider). A site whose checkout
 * needs a particular role can choose an existing account instead. The
 * choice is stored in state: it names a content entity, which differs
 * between environments and has no place in exported configuration.
 */
class ProbeAccount {

  /**
   * State key holding the probe account's user ID.
   */
  public const string STATE_UID = 'commerce_payment_page_integrity.probe_uid';

  /**
   * State key recording that this module created the account.
   */
  public const string STATE_CREATED = 'commerce_payment_page_integrity.probe_uid_created';

  /**
   * Constructs a ProbeAccount.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\State\StateInterface $state
   *   The state store.
   * @param \Drupal\Core\Password\PasswordGeneratorInterface $passwordGenerator
   *   The password generator.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected StateInterface $state,
    protected PasswordGeneratorInterface $passwordGenerator,
  ) {}

  /**
   * Loads the probe account, if one is set and still exists.
   */
  public function load(): ?UserInterface {
    $uid = (int) $this->state->get(self::STATE_UID, 0);
    if ($uid <= 0) {
      return NULL;
    }
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    return $user instanceof UserInterface ? $user : NULL;
  }

  /**
   * Returns the probe account, creating the module's own one if needed.
   */
  public function ensure(): UserInterface {
    $user = $this->load();
    if ($user) {
      return $user;
    }
    $storage = $this->entityTypeManager->getStorage('user');
    $name = 'payment_page_probe';
    $suffix = 0;
    while ($storage->loadByProperties(['name' => $name])) {
      $name = 'payment_page_probe_' . (++$suffix);
    }
    $user = $storage->create([
      'name' => $name,
      'pass' => $this->passwordGenerator->generate(32),
      'status' => 1,
    ]);
    assert($user instanceof UserInterface);
    $user->save();
    $this->state->set(self::STATE_UID, (int) $user->id());
    $this->state->set(self::STATE_CREATED, (int) $user->id());
    return $user;
  }

  /**
   * Uses an existing account as the probe account.
   *
   * @param \Drupal\user\UserInterface $user
   *   The account.
   */
  public function set(UserInterface $user): void {
    $this->state->set(self::STATE_UID, (int) $user->id());
  }

  /**
   * Whether the current probe account was created by this module.
   */
  public function isModuleAccount(): bool {
    $uid = (int) $this->state->get(self::STATE_UID, 0);
    return $uid > 0 && $uid === (int) $this->state->get(self::STATE_CREATED, 0);
  }

  /**
   * Deletes the account this module created, if it still exists.
   */
  public function deleteModuleAccount(): void {
    $uid = (int) $this->state->get(self::STATE_CREATED, 0);
    if ($uid > 0) {
      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      $user?->delete();
    }
    $this->state->deleteMultiple([self::STATE_UID, self::STATE_CREATED]);
  }

}
