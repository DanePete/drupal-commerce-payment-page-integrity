<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity_test\Form;

use Drupal\Core\Ajax\AddJsCommand;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\HtmlCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;

/**
 * A made-up payment page with an AJAX rebuild and a dialog link.
 */
class PaymentForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_test_payment';
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['#attached']['library'][] = 'core/drupal.ajax';
    $form['#attached']['library'][] = 'commerce_payment_page_integrity_test/authorized';
    $form['card'] = ['#type' => 'textfield', '#title' => $this->t('Card holder')];
    $form['result'] = ['#markup' => '<div id="cppi-test-result"></div><div id="cppi-test-hidden"></div>'];
    $form['refresh'] = [
      '#type' => 'button',
      '#value' => $this->t('Refresh'),
      '#ajax' => ['callback' => '::refresh'],
    ];
    $form['terms'] = [
      '#type' => 'link',
      '#title' => $this->t('Terms'),
      '#url' => Url::fromRoute('commerce_payment_page_integrity_test.dialog'),
      '#attributes' => ['class' => ['use-ajax'], 'id' => 'cppi-test-terms'],
    ];
    return $form;
  }

  /**
   * Answers the AJAX rebuild with unauthorized scripts.
   *
   * One comes as an attached library; the other is written into the markup
   * the response inserts, which Drupal's AJAX code (through jQuery) turns
   * into a script element of its own, so 'strict-dynamic' trusts it.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  public function refresh(array &$form, FormStateInterface $form_state): AjaxResponse {
    $response = new AjaxResponse();
    $response->addCommand(new HtmlCommand('#cppi-test-result', 'refreshed<script src="data:text/javascript,window.cppiAjaxMarkupRan%20%3D%20true%3B"></script>'));
    // Scripts the HTML5 parser does not see as a browser does: after an
    // empty comment written <!--->, inside an SVG style element (which holds
    // markup, and the <p> leaves the SVG), and after the SVG was left; and
    // one added by an add_js command of the callback's own.
    $response->addCommand(new HtmlCommand('#cppi-test-hidden', '<!---><script src="data:text/javascript,window.cppiCommentRan%20%3D%20true%3B"></script>-->'
      . '<svg><style><p><script src="data:text/javascript,window.cppiSvgStyleRan%20%3D%20true%3B"></script></p></style></svg>'
      . '<svg><p><script src="data:text/javascript,window.cppiSvgRan%20%3D%20true%3B"></script></p></svg>'));
    $response->addCommand(new AddJsCommand([['src' => 'data:text/javascript,window.cppiAddJsRan%20%3D%20true%3B']]));
    $response->addAttachments(['library' => ['commerce_payment_page_integrity_test/ajax_unauthorized']]);
    return $response;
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
  }

}
