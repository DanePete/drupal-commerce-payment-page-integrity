<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Controller;

use Drupal\commerce_payment_page_integrity\Admin\AdminFormatter;
use Drupal\commerce_payment_page_integrity\Form\ListFilterForm;
use Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver;
use Drupal\commerce_payment_page_integrity\Report\ViolationRecorder;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lists the violation reports browsers sent.
 */
class ViolationListController extends ControllerBase {

  use AutowireTrait;

  /**
   * Constructs a ViolationListController.
   *
   * @param \Drupal\commerce_payment_page_integrity\Report\ViolationRecorder $recorder
   *   The violation recorder.
   * @param \Drupal\commerce_payment_page_integrity\Page\SensitivePageResolver $pageResolver
   *   The payment page resolver.
   * @param \Drupal\commerce_payment_page_integrity\Admin\AdminFormatter $formatter
   *   The admin formatter.
   */
  public function __construct(
    protected ViolationRecorder $recorder,
    protected SensitivePageResolver $pageResolver,
    protected AdminFormatter $formatter,
  ) {}

  /**
   * Builds the list.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function list(Request $request): array {
    $pages = [];
    foreach ($this->pageResolver->all() as $page) {
      $pages[$page->id] = $page->label;
    }
    $page_id = (string) $request->query->get('page_id', '');
    $page_id = isset($pages[$page_id]) ? $page_id : '';
    $noise = $request->query->get('noise') === '1' ? '1' : '';

    $build['intro'] = [
      '#markup' => '<p>' . $this->t("Reports come from visitors' browsers and anyone can send one, so they are signals to investigate, not proof. Identical reports are counted on one row. URLs are stored without query strings, and card-number-like digits and email addresses are removed before anything is stored.") . '</p>',
    ];
    $build['filters'] = $this->formBuilder()->getForm(ListFilterForm::class, 'commerce_payment_page_integrity.violations', [
      'page_id' => ['label' => $this->t('Page'), 'options' => $pages],
      'noise' => [
        'label' => $this->t('Browser extensions'),
        'options' => ['1' => $this->t('Include reports caused by browser extensions')],
      ],
    ], ['page_id' => $page_id, 'noise' => $noise]);

    $rows = [];
    foreach ($this->recorder->list(['page_id' => $page_id, 'include_noise' => (bool) $noise]) as $row) {
      // Reports over the allowance have no detail of their own, only a count.
      if ($row['directive'] === 'flood') {
        $rows[] = [
          $this->formatter->page((string) $row['page_id']),
          [
            'data' => $this->t('Reports of new kinds beyond the hourly allowance, counted but not stored'),
            'colspan' => 5,
          ],
          (int) $row['occurrences'],
          ['data' => $this->formatter->ago((int) $row['last_seen']), 'class' => ['cppi-nowrap']],
        ];
        continue;
      }
      $rows[] = [
        $this->formatter->page((string) $row['page_id']),
        (string) $row['directive'],
        ['data' => $this->formatter->code((string) $row['blocked']), 'class' => ['cppi-break']],
        [
          // A line number means nothing without the file it is in.
          'data' => $this->formatter->code($row['source_file'] !== '' ? $row['source_file'] . ((int) $row['line'] ? ':' . $row['line'] : '') : ''),
          'class' => ['cppi-break'],
        ],
        ['data' => $this->formatter->code((string) $row['sample']), 'class' => ['cppi-break']],
        $row['disposition'] === 'report' ? $this->t('Reported (ran)') : $this->t('Blocked'),
        (int) $row['occurrences'],
        ['data' => $this->formatter->ago((int) $row['last_seen']), 'class' => ['cppi-nowrap']],
      ];
    }
    $build['table'] = $this->formatter->scrollable([
      '#type' => 'table',
      '#caption' => $this->t('Violation reports'),
      '#header' => [
        $this->t('Page'),
        $this->t('Directive'),
        $this->t('Blocked'),
        $this->t('Source'),
        $this->t('Sample'),
        $this->t('Outcome'),
        $this->t('Count'),
        $this->t('Last seen'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No reports. Reports arrive once the payment page policy is report-only or enforced.'),
      '#attributes' => ['class' => ['cppi-table']],
    ]);
    $build['pager'] = ['#type' => 'pager'];
    $build['#attached']['library'][] = 'commerce_payment_page_integrity/admin';
    $build['#cache'] = [
      'contexts' => ['url.query_args', 'user.permissions'],
      'tags' => array_merge([ViolationRecorder::CACHE_TAG], $this->pageResolver->cacheTags()),
      'max-age' => 300,
    ];
    return $build;
  }

}
