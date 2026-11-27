/**
 * @file
 * Marks tables that continue past the right edge of their scroll region.
 *
 * A native scrollbar is easy to miss, and on touch screens it often only
 * appears once scrolling has started, so columns off to the right would go
 * unseen. The cue lives on the region's parent, not inside the scrolling
 * element, so it stays put while the table scrolls under it.
 */
((Drupal, once) => {
  /**
   * Shows the cue while there is more of the table to the right.
   *
   * @param {HTMLElement} region
   *   The scrolling element.
   */
  function update(region) {
    const more =
      region.scrollWidth - region.clientWidth - Math.abs(region.scrollLeft) > 2;
    region.parentElement.classList.toggle('cppi-scroll-shell--more', more);
  }

  /**
   * Adds the scroll cue to every scrolling table region.
   *
   * @type {Drupal~behavior}
   */
  Drupal.behaviors.commercePaymentPageIntegrityScrollCue = {
    attach(context) {
      once('cppi-scroll-cue', '.cppi-scroll', context).forEach((region) => {
        const cue = document.createElement('span');
        cue.className = 'cppi-scroll-cue';
        cue.setAttribute('aria-hidden', 'true');
        region.parentElement.appendChild(cue);
        region.addEventListener('scroll', () => update(region), {
          passive: true,
        });
        // A resize catches a window resize, a reflow and a closed details
        // element opening, which a single measurement on attach would miss.
        if ('ResizeObserver' in window) {
          new ResizeObserver(() => update(region)).observe(region);
        }
        update(region);
      });
    },
  };
})(Drupal, once);
