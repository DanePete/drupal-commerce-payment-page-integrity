<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * The filter bar above the admin listings.
 *
 * Filters live in the query string, so a filtered listing can be bookmarked
 * and linked to from alerts and the overview; submitting redirects there.
 */
class ListFilterForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_list_filter';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $route
   *   The listing route to redirect to.
   * @param array<string, array{label: \Drupal\Core\StringTranslation\TranslatableMarkup, options: array<string, mixed>}> $filters
   *   Filter definitions keyed by query parameter.
   * @param array<string, string> $values
   *   The current values.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $route = '', array $filters = [], array $values = []): array {
    $form_state->set('route', $route);
    $form_state->set('filters', array_keys($filters));
    $form['#attributes']['class'][] = 'cppi-filters';
    $form['#attached']['library'][] = 'commerce_payment_page_integrity/admin';
    $form['#attributes']['role'] = 'search';
    $form['#attributes']['aria-label'] = $this->t('Filter the list');
    foreach ($filters as $name => $filter) {
      $form[$name] = [
        '#type' => 'select',
        '#title' => $filter['label'],
        '#options' => ['' => $this->t('- Any -')] + $filter['options'],
        '#default_value' => $values[$name] ?? '',
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = ['#type' => 'submit', '#value' => $this->t('Filter')];
    if (array_filter($values)) {
      $form['actions']['reset'] = [
        '#type' => 'link',
        '#title' => $this->t('Reset'),
        '#url' => Url::fromRoute($route),
        '#attributes' => ['class' => ['button']],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $query = [];
    foreach ((array) $form_state->get('filters') as $name) {
      $value = (string) $form_state->getValue($name);
      if ($value !== '') {
        $query[$name] = $value;
      }
    }
    $form_state->setRedirect((string) $form_state->get('route'), [], ['query' => $query]);
  }

}
