<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Controller;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Monitor\PageRepository;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Url;

/**
 * Lists the payment pages and their monitoring state.
 */
class PageListController extends ControllerBase {

  use AutowireTrait;

  /**
   * Constructs a PageListController.
   *
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Monitor\PageRepository $pages
   *   The page repository.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected SensitivePageResolver $pageResolver,
    protected PageRepository $pages,
    protected AdminFormatter $formatter,
  ) {}

  /**
   * Builds the list.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function list(): array {
    $states = $this->pages->loadAll();
    $rows = [];
    foreach ($this->pageResolver->all() as $page) {
      $state = $states[$page->id] ?? NULL;
      if ($state === NULL || $state['baseline_headers'] === NULL) {
        $baseline = $this->t('None yet');
      }
      elseif ($state['baseline_by'] === 0) {
        $baseline = $this->t('Not reviewed');
      }
      else {
        $baseline = $this->t('Reviewed');
      }
      $result = $this->formatter->checkResult($state['last_check_status'] ?? NULL);
      $rows[] = [
        [
          'data' => [
            '#type' => 'link',
            '#title' => $page->label,
            '#url' => Url::fromRoute('commerce_payment_page_integrity.page', ['page_id' => $page->id]),
          ],
        ],
        $page->probeable ? $this->t('Yes') : ['data' => ['#plain_text' => (string) $this->t('No: @why', ['@why' => $page->probeNote])]],
        $baseline,
        ['data' => $this->formatter->ago($state['last_check_at'] ?? 0), 'class' => ['cppi-nowrap']],
        $result,
      ];
    }
    $build['intro'] = [
      '#markup' => '<p>' . $this->t('Checkout steps holding a payment pane, the review step, and any route marked in the settings. Each carries the payment page policy, serves its scripts individually so each can be authorized, and is never cached by the anonymous page cache.') . '</p>',
    ];
    $build['table'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Payment pages'),
      '#header' => [
        $this->t('Page'),
        $this->t('Checked by the schedule'),
        $this->t('Header baseline'),
        $this->t('Last check'),
        $this->t('Result'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No payment pages: no enabled checkout flow has a payment step, and no route is marked. Review the settings.'),
    ]);
    $build['#cache'] = [
      'contexts' => ['user.permissions'],
      'tags' => array_merge([PageRepository::CACHE_TAG], $this->pageResolver->cacheTags()),
      // "Last check" is relative to now.
      'max-age' => 300,
    ];
    return $build;
  }

}
