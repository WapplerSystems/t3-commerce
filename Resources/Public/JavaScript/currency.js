/*
 * ws_commerce: catalog prices in a display currency (Magento: display currencies).
 * The store charges in its own currency; converted prices are a guide. Rates come from <site base>_commerce/currency
 * (not from the cached page), the choice is kept in localStorage. Several switchers on one page (header and catalog)
 * stay in sync; the rates are fetched once. No inline script (CSP).
 */
(() => {
    'use strict';

    const roots = Array.from(document.querySelectorAll('[data-wsc-currency]'));
    if (roots.length === 0 || !window.fetch || !window.Intl) {
        return;
    }
    const KEY = 'wsc-currency';
    const base = roots[0].dataset.wscBase;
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
        roots.forEach((root) => {
            const note = root.querySelector('.wsc-currency__note');
            if (note) {
                note.hidden = !rate;
                note.textContent = rate ? data.note : '';
            }
            const select = root.querySelector('select');
            select.value = rate ? currency : base;
            select.title = rate ? data.note : '';
        });
    };

    fetch(roots[0].dataset.wscCurrency, { headers: { Accept: 'application/json' } })
        .then((response) => (response.ok ? response.json() : null))
        .then((json) => {
            if (!json || !json.rates) {
                return;
            }
            data = json;
            roots.forEach((root) => {
                const select = root.querySelector('select');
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
                select.addEventListener('change', () => {
                    write(select.value);
                    apply(select.value);
                });
            });
            apply(read());
            // prices put in later (variant choice of the detail page)
            document.addEventListener('wsc:prices-changed', () => apply(read()));
        })
        .catch(() => { /* rates not available: the store's currency stays */ });
})();
