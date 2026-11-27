<?php

declare(strict_types=1);

namespace Drupal\commerce_payment_page_integrity\Form;

use Drupal\commerce_payment_page_integrity\History\StoredMessage;
use Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Runs the change and tamper check now, as a batch.
 */
class RunCheckForm extends ConfirmFormBase {

  use AutowireTrait;

  /**
   * Constructs a RunCheckForm.
   *
   * @param \Drupal\commerce_payment_page_integrity\Monitor\IntegrityCheck $check
   *   The scheduled check.
   */
  public function __construct(
    protected IntegrityCheck $check,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'commerce_payment_page_integrity_run_check';
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Run the payment page change and tamper check now?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('The check signs in as the probe account, creates a cart, requests each payment page and its scripts over HTTP, and deletes the cart afterwards. Some payment gateways contact their provider when their checkout pane is displayed, exactly as for a customer. The step that processes payment is never requested.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Run the check');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('commerce_payment_page_integrity.overview');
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
    $batch = (new BatchBuilder())
      ->setTitle($this->t('Checking payment pages'))
      ->setInitMessage($this->t('Preparing the check.'))
      ->setProgressMessage($this->t('Step @current of @total.'))
      ->setErrorMessage($this->t('The check stopped with an error; see the log.'))
      ->addOperation([self::class, 'batchStart'], [])
      ->addOperation([self::class, 'batchPages'], [])
      ->addOperation([self::class, 'batchFinish'], [])
      ->setFinishCallback([self::class, 'batchFinished']);
    batch_set($batch->toArray());
    $form_state->setRedirect('commerce_payment_page_integrity.pages');
  }

  /**
   * Batch operation: prepares the run.
   *
   * @param array<string, mixed> $context
   *   The batch context.
   */
  public static function batchStart(array &$context): void {
    $context['results']['run'] = self::service()->start('manual');
    $context['message'] = t('Prepared the probe cart.');
  }

  /**
   * Batch operation: checks one page per call.
   *
   * @param array<string, mixed> $context
   *   The batch context.
   */
  public static function batchPages(array &$context): void {
    $run = &$context['results']['run'];
    if (!isset($context['sandbox']['remaining'])) {
      $context['sandbox']['remaining'] = $run['error'] === NULL ? $run['pending'] : [];
      $context['sandbox']['total'] = max(1, count($context['sandbox']['remaining']));
    }
    $page_id = array_shift($context['sandbox']['remaining']);
    if ($page_id !== NULL) {
      self::service()->checkPage($run, $page_id);
      $context['message'] = t('Checked @page.', ['@page' => $page_id]);
    }
    $done = $context['sandbox']['total'] - count($context['sandbox']['remaining']);
    $context['finished'] = $context['sandbox']['remaining'] ? $done / $context['sandbox']['total'] : 1;
  }

  /**
   * Batch operation: cleans up and records the run.
   *
   * @param array<string, mixed> $context
   *   The batch context.
   */
  public static function batchFinish(array &$context): void {
    $context['results']['summary'] = self::service()->finish($context['results']['run']);
  }

  /**
   * Batch finish callback.
   *
   * @param bool $success
   *   Whether the batch completed.
   * @param array<string, mixed> $results
   *   The results.
   */
  public static function batchFinished(bool $success, array $results): void {
    $summary = $results['summary'] ?? NULL;
    if (!$success || !is_array($summary)) {
      \Drupal::messenger()->addError(t('The check did not complete.'));
      return;
    }
    $message = t('Check finished: @message', ['@message' => StoredMessage::text($summary['message_template'] ?? NULL, (string) $summary['message'])]);
    if ($summary['status'] === 'failed') {
      \Drupal::messenger()->addError($message);
    }
    elseif (in_array($summary['status'], ['findings', 'incomplete'], TRUE)) {
      \Drupal::messenger()->addWarning($message);
    }
    else {
      \Drupal::messenger()->addStatus($message);
    }
  }

  /**
   * Returns the check service; batch callbacks are static.
   */
  protected static function service(): IntegrityCheck {
    return \Drupal::service(IntegrityCheck::class);
  }

}
