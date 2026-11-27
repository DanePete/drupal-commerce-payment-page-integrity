<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Asset;

use Drupal\commerce_payment_page_integrity\Page\SensitivePageContext;
use Drupal\Core\Asset\AssetResolverInterface;
use Drupal\Core\Asset\AttachedAssetsInterface;
use Drupal\Core\Language\LanguageInterface;

/**
 * Serves payment page JavaScript unaggregated.
 *
 * An aggregate is generated content whose name and bytes change whenever any
 * of its files change, so it cannot be authorized, pinned or compared file by
 * file. On payment pages each script is therefore its own element: one
 * inventory item, one nonce decision, one integrity value. CSS is untouched;
 * stylesheets are not payment page scripts.
 *
 * The resolver caches by library set and the optimize flag, so payment pages
 * get their own cache entries and other pages keep their aggregates.
 */
class PaymentPageAssetResolver implements AssetResolverInterface {

  /**
   * Constructs a PaymentPageAssetResolver.
   *
   * @param \Drupal\Core\Asset\AssetResolverInterface $inner
   *   The decorated asset resolver.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageContext $context
   *   The payment page context.
   */
  public function __construct(
    protected AssetResolverInterface $inner,
    protected SensitivePageContext $context,
  ) {}

  /**
   * {@inheritdoc}
   *
   * Drupal 12 adds a fourth argument, $with_dependencies; it is passed on as
   * it comes, so that this decorator works on both.
   *
   * @return array<string, array<string, mixed>>
   *   The CSS assets.
   */
  public function getCssAssets(AttachedAssetsInterface $assets, $optimize, ?LanguageInterface $language = NULL, bool ...$more) {
    return $this->inner->getCssAssets($assets, $optimize, $language, ...$more);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<mixed>
   *   The font assets.
   */
  public function getFontAssets(AttachedAssetsInterface $assets, ?LanguageInterface $language = NULL): array {
    return $this->inner->getFontAssets($assets, $language);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<mixed>
   *   The header and footer JavaScript assets.
   */
  public function getJsAssets(AttachedAssetsInterface $assets, $optimize, ?LanguageInterface $language = NULL, bool ...$more) {
    if ($optimize && $this->context->page() !== NULL) {
      $optimize = FALSE;
    }
    return $this->inner->getJsAssets($assets, $optimize, $language, ...$more);
  }

}
