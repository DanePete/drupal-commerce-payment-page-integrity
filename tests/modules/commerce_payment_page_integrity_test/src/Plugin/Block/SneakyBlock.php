<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity_test\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * A block that is never cached, so BigPipe delivers it in a placeholder.
 */
#[Block(
  id: 'commerce_payment_page_integrity_test_sneaky',
  admin_label: new TranslatableMarkup('Made-up chat widget'),
)]
class SneakyBlock extends BlockBase {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function build(): array {
    return [
      '#markup' => '<p>Chat with us</p>',
      '#attached' => ['library' => ['commerce_payment_page_integrity_test/sneaky']],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return 0;
  }

}
