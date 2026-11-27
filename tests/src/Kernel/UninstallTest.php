<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_order\Entity\Order;
use Drupal\commerce_payment_page_integrity\Commerce\ProbeCart;
use Drupal\commerce_payment_page_integrity\History\EventLog;
use Drupal\commerce_payment_page_integrity\Inventory\ObservedScript;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptInventory;
use Drupal\commerce_payment_page_integrity\Inventory\ScriptType;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeAccount;
use Drupal\commerce_payment_page_integrity\Monitor\ProbeToken;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that uninstalling removes everything the module created.
 */
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class UninstallTest extends IntegrityKernelTestBase {

  /**
   * Tables, config, state, key-value, the probe account and its carts go.
   */
  public function testUninstall(): void {
    $inventory = $this->container()->get(ScriptInventory::class);
    $inventory->recordObservation($this->page(), [new ObservedScript(ScriptType::File, 'a.js', 'sha384-' . str_repeat('A', 64))], 'live');
    $probe = $this->container()->get(ProbeAccount::class)->ensure();
    $cart = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'uid' => $probe->id(),
      'cart' => TRUE,
      'state' => 'draft',
    ]);
    // The check marks its carts; only marked ones are the module's to delete.
    $cart->setData(ProbeCart::DATA_KEY, TRUE);
    $cart->save();
    $customer = $this->createUser();
    $other = Order::create([
      'type' => 'default',
      'store_id' => $this->store->id(),
      'uid' => $customer->id(),
      'cart' => TRUE,
      'state' => 'draft',
    ]);
    $other->save();
    $state = $this->container()->get('state');
    $state->set(ProbeCart::STATE_VARIATION, 5);
    $state->set(IntegrityCheck::STATE_LAST, ['started' => 1, 'status' => 'ok']);
    $this->container()->get(ProbeToken::class)->verify($this->container()->get(ProbeToken::class)->create('/x'), '/x');
    $this->assertNotEmpty($this->container()->get('keyvalue.expirable')->get(ProbeToken::COLLECTION)->getAll());

    $this->container()->get(EventLog::class)->log('evidence_exported', 'The evidence was exported.');
    $this->container()->get('module_installer')->uninstall(['commerce_payment_page_integrity']);

    $schema = \Drupal::database()->schema();
    foreach (static::TABLES as $table) {
      $this->assertFalse($schema->tableExists($table), $table . ' is dropped.');
    }
    $this->assertTrue(\Drupal::config('commerce_payment_page_integrity.settings')->isNew());
    foreach ([
      ProbeAccount::STATE_UID,
      ProbeAccount::STATE_CREATED,
      ProbeCart::STATE_VARIATION,
      IntegrityCheck::STATE_LAST,
      IntegrityCheck::STATE_LAST_SUCCESS,
      ScriptInventory::REVIEWED_STATE,
    ] as $key) {
      $this->assertNull(\Drupal::state()->get($key), $key . ' is deleted.');
    }
    $this->assertSame([], \Drupal::keyValueExpirable(ProbeToken::COLLECTION)->getAll());
    $this->assertNull(User::load($probe->id()), 'The probe account the module created is deleted.');
    $this->assertNull(Order::load($cart->id()), 'Its cart is deleted.');
    $this->assertNotNull(Order::load($other->id()), 'Customer carts are untouched.');
  }

  /**
   * An account the merchant chose as the probe account is kept.
   */
  public function testChosenAccountKept(): void {
    $chosen = $this->createUser();
    $this->container()->get(ProbeAccount::class)->set($chosen);
    $this->container()->get('module_installer')->uninstall(['commerce_payment_page_integrity']);
    $this->assertNotNull(User::load($chosen->id()));
  }

  /**
   * The evidence cannot be uninstalled away before it has been exported.
   */
  public function testRefusedUntilExported(): void {
    $inventory = $this->container()->get(ScriptInventory::class);
    $inventory->recordObservation($this->page(), [new ObservedScript(ScriptType::File, 'a.js', 'sha384-' . str_repeat('A', 64))], 'live');
    $reasons = $this->reasons();
    $this->assertNotEmpty($reasons, 'The history holds evidence nobody exported.');
    $this->assertStringContainsString('Export them first', implode(' ', $reasons));

    $this->container()->get(EventLog::class)->log('evidence_exported', 'The evidence was exported.');
    $this->assertSame([], $this->reasons());

    // A week later the export is too old to count.
    \Drupal::database()->update('cppi_event')->fields(['created' => \Drupal::time()->getCurrentTime() - 86400 * 8])->condition('type', 'evidence_exported')->execute();
    $this->assertNotEmpty($this->reasons());
  }

  /**
   * Returns the reasons the module cannot be uninstalled now.
   *
   * @return list<string>
   *   The reasons.
   *
   * @phpstan-impure
   */
  protected function reasons(): array {
    $all = $this->container()->get('module_installer')->validateUninstall(['commerce_payment_page_integrity']);
    return array_values(array_map('strval', array_merge([], ...array_values($all))));
  }

}
