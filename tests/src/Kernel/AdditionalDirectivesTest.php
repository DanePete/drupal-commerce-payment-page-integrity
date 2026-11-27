<?php

declare(strict_types=1);

namespace Drupal\Tests\commerce_payment_page_integrity\Kernel;

use Drupal\commerce_payment_page_integrity\Policy\PaymentPagePolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Directives that arrive by configuration import are validated like typed ones.
 *
 * The settings form refuses a source such as "x; script-src-elem *", but
 * configuration can be imported without the form. The policy must not carry
 * what the form would have refused.
 */
#[CoversClass(PaymentPagePolicy::class)]
#[Group('commerce_payment_page_integrity')]
#[RunTestsInSeparateProcesses]
class AdditionalDirectivesTest extends IntegrityKernelTestBase {

  /**
   * Smuggled directives and script directives are dropped.
   */
  public function testImportedDirectivesAreRevalidated(): void {
    $this->config('commerce_payment_page_integrity.settings')->set('policy.additional_directives', [
      [
        'directive' => 'frame-src',
        'sources' => ['https://ok.example.test', 'https://a.example.test; script-src-elem *'],
      ],
      ['directive' => 'script-src', 'sources' => ['*']],
      ['directive' => 'connect-src', 'sources' => ["'self'", 'https://api.example.test']],
    ])->save();
    $request = Request::create('https://shop.example.test/checkout/1/review');
    $stack = $this->container()->get('request_stack');
    $stack->push($request);
    try {
      $inputs = $this->container()->get(PaymentPagePolicy::class)->inputs($this->page(), $request);
    }
    finally {
      $stack->pop();
    }
    $this->assertSame([
      'frame-src' => ['https://ok.example.test'],
      'connect-src' => ["'self'", 'https://api.example.test'],
    ], $inputs->additionalDirectives);
  }

}
