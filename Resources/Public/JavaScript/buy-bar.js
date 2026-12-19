/*
 * Buy bar of the detail page (phones): shown while the add-to-cart button is out of view above, hidden while it is
 * visible or still below. The bar's button submits the form (browser validation included) or, if a variant is still to
 * choose, scrolls back and focuses the choice. CSS hides the bar on wide screens. No inline script (CSP).
 */
(() => {
    'use strict';
    const bar = document.querySelector('[data-wsc-buybar]');
    const form = bar && document.getElementById(bar.dataset.wscForm);
    if (!bar || !form) {
        return;
    }
    const submit = form.querySelector('button[type="submit"]') || form;
    const root = document.documentElement;

    // a scroll listener rather than an IntersectionObserver: that one only reports changes, and a jump past the
    // button (anchor link, restored scroll position) is none
    let queued = false;
    const update = () => {
        queued = false;
        // only once the button has left the screen at the top – not before the visitor reached it
        const show = submit.getBoundingClientRect().bottom < 0;
        if (bar.hidden === show) {
            bar.hidden = !show;
            root.classList.toggle('wsc-has-buybar', show);
        }
    };
    const queue = () => {
        if (!queued) {
            queued = true;
            window.requestAnimationFrame(update);
        }
    };
    window.addEventListener('scroll', queue, {passive: true});
    window.addEventListener('resize', queue, {passive: true});
    update();

    bar.querySelector('button').addEventListener('click', () => {
        // an incomplete variant choice is caught by the form itself (product-detail.js): it names and focuses the axis
        const variant = form.querySelector('[data-wsc-variant-input]');
        if (variant && variant.value === '') {
            const choice = form.querySelector('[data-wsc-variant-choice]');
            if (choice) {
                choice.scrollIntoView({behavior: 'smooth', block: 'center'});
            }
        }
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    });
})();
