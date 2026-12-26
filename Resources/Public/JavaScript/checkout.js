/*
 * ws_commerce checkout: progressive enhancement of the checkout form (EXT:form); it works without this file.
 * - "Discard order" (commerce.checkout.editItems) asks for confirmation (data-wsc-confirm).
 * - A changed country shipping or payment method or the "same address" checkbox recalculates at once (submits the
 *   "recalculate" button of the form): costs, available methods and tax depend on them. The visible "recalculate"
 *   button is then only needed for the coupon field.
 * - The order button cannot be clicked twice, and is disabled below the minimum order value.
 * - After a redirect with an error message the message gets the focus.
 * - The order summary is folded to one line with the total on phones.
 * Showing and hiding the different shipping address is done by EXT:form's live conditions.
 */
(() => {
    'use strict';

    // Order summary: folded to one line with the total on phones, always open beside the form on wide screens
    const summary = document.querySelector('#wsc-checkout [data-wsc-summary]');
    if (summary) {
        const wide = window.matchMedia('(min-width: 60rem)');
        const apply = () => { summary.open = wide.matches; };
        apply();
        wide.addEventListener('change', apply);
        summary.querySelector('summary').addEventListener('click', (event) => {
            if (wide.matches) {
                event.preventDefault();
            }
        });
    }

    const form = document.querySelector('#wsc-checkout form');
    if (!form) {
        return;
    }
    const recalculateButton = form.querySelector('[data-wsc-recalculate-default]') || form.querySelector('[data-wsc-recalculate-button]');
    const recalculate = () => {
        if (recalculateButton) {
            form.requestSubmit ? form.requestSubmit(recalculateButton) : recalculateButton.click();
        }
    };
    form.querySelectorAll('[data-wsc-recalculate]').forEach((input) => {
        input.addEventListener('change', recalculate);
    });

    // below the minimum order value the order button is disabled and points to the hint (the server refuses anyway)
    const minimum = form.querySelector('[data-wsc-below-minimum]');
    if (minimum) {
        form.querySelectorAll('button[type="submit"]:not([data-wsc-recalculate-default]):not([data-wsc-recalculate-button])').forEach((button) => {
            button.disabled = true;
            button.setAttribute('aria-describedby', minimum.dataset.wscBelowMinimum);
        });
    }

    form.addEventListener('submit', (event) => {
        const submitter = event.submitter;
        if (!submitter || submitter.matches('[data-wsc-recalculate-default], [data-wsc-recalculate-button]')) {
            return;
        }
        // "discard order" (items in the checkout) asks first
        if (submitter.dataset.wscConfirm && !window.confirm(submitter.dataset.wscConfirm)) {
            event.preventDefault();
            return;
        }
        // no double orders by double clicks
        window.setTimeout(() => { submitter.disabled = true; }, 0);
    });

    const notice = document.querySelector('[data-wsc-focus]');
    if (notice) {
        notice.focus();
    }
})();
