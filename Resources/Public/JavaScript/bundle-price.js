/*
 * ws_commerce: live price of a bundle while the customer chooses (detail page). No inline script (CSP).
 *
 * dynamic price: sum of the chosen products' prices × their quantities; fixed price: the bundle's own price plus the
 * surcharges × quantities – both times the number of bundles. Uses the prices of one piece; the cart calculates the
 * binding price (tier prices at larger quantities). The number format is taken from a price the server formatted
 * (data-wsc-price-format = 1234567.89), so the total looks like every other price on the page.
 */
(() => {
    'use strict';

    document.querySelectorAll('form[data-wsc-bundle]').forEach((form) => {
        const output = form.querySelector('[data-wsc-bundle-amount]');
        const box = form.querySelector('[data-wsc-bundle-total]');
        if (!output || !box) {
            return;
        }
        const fixed = form.dataset.wscBundle === 'fixed';
        const base = parseFloat(form.dataset.wscBundleBase || '0') || 0;
        // the formatted sample may come wrapped in markup (display currencies): only its text counts
        const format = formatter((form.dataset.wscPriceFormat || '').replace(/<[^>]*>/g, ''));

        const chosen = () => {
            const list = [];
            form.querySelectorAll('input[data-wsc-selection]:checked, select option[data-wsc-selection]:checked').forEach((element) => {
                const uid = element.dataset.wscSelection;
                const qtyInput = form.querySelector(`[data-wsc-qty-for="${uid}"]`);
                const qty = qtyInput ? Math.max(1, parseInt(qtyInput.value, 10) || 1) : (parseInt(element.dataset.wscQty, 10) || 1);
                list.push({ price: parseFloat(element.dataset.wscPrice) || 0, qty });
            });
            return list;
        };

        const update = () => {
            const parts = chosen();
            let total = fixed ? base : 0;
            parts.forEach((part) => { total += part.price * part.qty; });
            const bundles = Math.max(1, parseInt((form.querySelector('[name="tx_wscommerce_cart[quantity]"]') || {}).value, 10) || 1);
            total *= bundles;
            // nothing chosen in a dynamic bundle: no total to show
            box.hidden = !fixed && parts.length === 0;
            output.textContent = format(Math.round(total * 100) / 100);
        };

        form.addEventListener('change', update);
        form.addEventListener('input', update);
        update();
    });

    /** "1.234.567,89 CHF" → a function that formats numbers the same way */
    function formatter(sample) {
        const match = sample.match(/^(.*?)1(\D?)234(\D?)567(\D)89(.*)$/s);
        if (!match) {
            return (value) => value.toFixed(2);
        }
        const [, prefix, group] = match;
        const decimal = match[4];
        const suffix = match[5];
        return (value) => {
            const negative = value < 0;
            const [whole, cents] = Math.abs(value).toFixed(2).split('.');
            const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, group);
            return (negative ? '−' : '') + prefix + grouped + decimal + cents + suffix;
        };
    }
})();
