<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Page;

use Drupal\Core\Form\FormStateInterface;

/**
 * A page provider with settings on the module's settings form.
 *
 * The provider stores its settings itself; the settings form only hosts its
 * elements in a section of their own.
 */
interface ConfigurableSensitivePageProviderInterface extends SensitivePageProviderInterface {

  /**
   * Returns the label of the provider's settings section.
   */
  public function settingsLabel(): string;

  /**
   * Builds the provider's settings elements.
   *
   * @param array<string, mixed> $element
   *   The section element, with "#tree" set.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state of the settings form.
   *
   * @return array<string, mixed>
   *   The section element with the provider's elements added.
   */
  public function buildSettings(array $element, FormStateInterface $form_state): array;

  /**
   * Validates the provider's settings.
   *
   * @param array<string, mixed> $element
   *   The built section element; use it to set errors on its children.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function validateSettings(array $element, FormStateInterface $form_state): void;

  /**
   * Saves the provider's settings.
   *
   * @param array<string, mixed> $element
   *   The built section element.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitSettings(array $element, FormStateInterface $form_state): void;

}
