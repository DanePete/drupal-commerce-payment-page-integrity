/**
 * @file
 * A stand-in for an authorized payment page script.
 */

((Drupal) => {
  window.cppiAuthorizedRan = true;
  Drupal.behaviors.commercePaymentPageIntegrityTestAuthorized = {
    attach() {
      document.documentElement.dataset.cppiAuthorized = 'ran';
    },
  };
})(Drupal);
