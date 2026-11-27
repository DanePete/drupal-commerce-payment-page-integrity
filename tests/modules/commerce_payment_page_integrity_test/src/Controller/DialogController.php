<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity_test\Controller;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\HtmlCommand;

/**
 * Answers a link on the payment page from a route that is not one.
 */
class DialogController {

  /**
   * Returns an AJAX response that attaches an unauthorized library.
   */
  public function dialog(): AjaxResponse {
    $response = new AjaxResponse();
    $response->addCommand(new HtmlCommand('#cppi-test-result', 'terms'));
    $response->addAttachments(['library' => ['commerce_payment_page_integrity_test/dialog_unauthorized']]);
    return $response;
  }

}
