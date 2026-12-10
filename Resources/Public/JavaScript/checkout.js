/*
 * ws_commerce checkout: progressive enhancement of the server-rendered form (it works without this file).
 * - A changed country, shipping or payment method recalculates at once (submits "update"): costs, available
 *   methods and tax depend on them. The visible "recalculate" button is then not needed.
 * - The different shipping address is folded away while "same as billing address" is checked.
 * - "Place order" first lets the browser check the required fields (the form has novalidate so that
 *   "recalculate" works with half-filled forms).
 * - After a redirect with errors the error summary gets the focus.
 */
(() => {
    'use strict';

    const form = document.getElementById('wsc-checkout');
    if (!form) {
        return;
    }

    const recalculate = () => {
        const button = form.querySelector('button[value="update"]');
        if (button) {
            form.requestSubmit ? form.requestSubmit(button) : button.click();
        }
    };

    form.querySelectorAll('[data-wsc-recalculate]').forEach((input) => {
        if (input.matches('[data-wsc-toggle]')) {
            return;
        }
        input.addEventListener('change', recalculate);
    });
    const recalcButton = form.querySelector('[data-wsc-recalculate-button]');
    if (recalcButton) {
        recalcButton.hidden = true;
    }

    form.querySelectorAll('[data-wsc-toggle]').forEach((checkbox) => {
        const target = document.getElementById(checkbox.dataset.wscToggle);
        if (!target) {
            return;
        }
        const apply = () => {
            target.hidden = checkbox.checked;
            target.querySelectorAll('input, select').forEach((field) => { field.disabled = checkbox.checked; });
        };
        apply();
        checkbox.addEventListener('change', apply);
    });

    form.addEventListener('submit', (event) => {
        const submitter = event.submitter;
        if (submitter && submitter.value === 'place' && !form.checkValidity()) {
            event.preventDefault();
            form.reportValidity();
            return;
        }
        // no double orders by double clicks
        if (submitter && submitter.value === 'place') {
            window.setTimeout(() => { submitter.disabled = true; }, 0);
        }
    });

    const summary = document.querySelector('[data-wsc-focus]');
    if (summary) {
        summary.focus();
    }
})();
