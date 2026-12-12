/*
 * ws_commerce: catalog prices in a display currency (Magento: display currencies).
 * The store charges in its own currency; converted prices are a guide. Rates come from <site base>_commerce/currency
 * (not from the cached page), the choice is kept in localStorage. No inline script (CSP).
 */
(() => {
    'use strict';

    const root = document.querySelector('[data-wsc-currency]');
    if (!root || !window.fetch || !window.Intl) {
        return;
    }
    const KEY = 'wsc-currency';
    const base = root.dataset.wscBase;
    const select = root.querySelector('select');
    const note = root.querySelector('.wsc-currency__note');
    const locale = document.documentElement.lang || undefined;
    let data = null;

    const read = () => { try { return localStorage.getItem(KEY) || base; } catch (e) { return base; } };
    const write = (value) => { try { localStorage.setItem(KEY, value); } catch (e) { /* private mode */ } };

    const apply = (currency) => {
        const rate = currency === base ? null : (data && data.rates ? data.rates[currency] : null);
        document.querySelectorAll('[data-wsc-amount]').forEach((element) => {
            if (element.dataset.wscOriginal === undefined) {
                element.dataset.wscOriginal = element.textContent;
            }
            if (!rate) {
                element.textContent = element.dataset.wscOriginal;
                return;
            }
            const amount = parseFloat(element.dataset.wscAmount) * parseFloat(rate);
            element.textContent = new Intl.NumberFormat(locale, { style: 'currency', currency }).format(amount);
        });
        note.hidden = !rate;
        note.textContent = rate ? data.note : '';
        select.value = rate ? currency : base;
    };

    fetch(root.dataset.wscCurrency, { headers: { Accept: 'application/json' } })
        .then((response) => (response.ok ? response.json() : null))
        .then((json) => {
            if (!json || !json.rates) {
                return;
            }
            data = json;
            // only currencies with a rate can be chosen
            [...select.options].forEach((option) => {
                if (option.value !== base && !json.rates[option.value]) {
                    option.remove();
                }
            });
            if (select.options.length < 2) {
                return;
            }
            root.hidden = false;
            apply(read());
            select.addEventListener('change', () => {
                write(select.value);
                apply(select.value);
            });
        })
        .catch(() => { /* rates not available: the store's currency stays */ });
})();
