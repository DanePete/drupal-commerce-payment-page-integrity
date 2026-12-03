<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity_test\Controller;

use Drupal\Core\Ajax\AddJsCommand;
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

  /**
   * Markup that hides scripts in the ways a parser can be made to miss.
   *
   * Each command carries one script a browser runs when Drupal's AJAX code
   * inserts it: an inline one, one after a noscript (raw text to a browser),
   * one in an SVG the browser has already left at the <p>, and one added
   * with an add_js command of its own rather than through a library.
   */
  public function markup(): AjaxResponse {
    $response = new AjaxResponse();
    $response->addCommand(new HtmlCommand('#cppi-test-result', 'plain<script>window.cppiMarkupInline = 1;</script>'));
    $response->addCommand(new HtmlCommand('#cppi-test-result', '<noscript><p title="</noscript><script>window.cppiMarkupNoscript = 1;</script>"></p></noscript>'));
    $response->addCommand(new HtmlCommand('#cppi-test-result', '<svg><p><script src="https://evil.example.test/svg-breakout.js"></script></p></svg>'));
    $response->addCommand(new AddJsCommand([['src' => 'https://evil.example.test/add-js.js']]));
    return $response;
  }

}
