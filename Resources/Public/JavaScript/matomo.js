/*
 * ws_commerce: Matomo e-commerce tracking (site setting commerce.analytics.matomo).
 *
 * Fills window._paq only – the site loads the Matomo tracker itself, with its own snippet or an extension. Runs in the
 * <head> before the page's JavaScript (asset priority, not deferred), the data comes in attributes of this tag:
 *
 * - data-wsc-matomo-view  {sku, name, categories, price} or {categories}: product / category page → setEcommerceView.
 *   Matomo takes the view only with the page view, so it has to be in the queue before trackPageView; a tracker
 *   snippet that ran earlier is caught up by putting the view in front of its trackPageView (queue not processed yet).
 * - data-wsc-matomo-order {id, grandTotal, subTotal, tax, shipping, discount, items}: confirmation page →
 *   trackEcommerceOrder (Matomo counts an order id once).
 * - cart: whenever cart-sync.js announces a cart version this browser has not reported yet (event "wsc:summary"),
 *   the cart is fetched from the summary endpoint (&analytics=1) → trackEcommerceCartUpdate. The last reported
 *   version is kept in localStorage, so several open tabs report a change once.
 * No inline script (CSP), no cookies of its own.
 */
(() => {
    'use strict';

    const script = document.currentScript;
    if (!script) {
        return;
    }
    // always window._paq at the time of the call: matomo.js replaces the queue array with its own object when it loads
    const queue = () => (window._paq = window._paq || []);
    const push = (call) => queue().push(call);
    const KEY = 'wsc-matomo-cart';

    const json = (name) => {
        try {
            return JSON.parse(script.getAttribute('data-wsc-matomo-' + name) || 'null');
        } catch (e) {
            return null;
        }
    };
    const categories = (list) => (Array.isArray(list) && list.length > 0 ? list : false);
    const addItems = (items) => (items || []).forEach((item) => {
        push(['addEcommerceItem', item.sku, item.name, categories(item.categories), item.price, item.quantity]);
    });

    const view = json('view');
    if (view) {
        const call = ['setEcommerceView', view.sku || false, view.name || false, categories(view.categories),
            typeof view.price === 'number' ? view.price : false];
        // the tracker has loaded already: the page view is sent, too late for the view
        const waiting = queue();
        if (Array.isArray(waiting)) {
            const pageView = waiting.findIndex((entry) => Array.isArray(entry) && entry[0] === 'trackPageView');
            if (pageView >= 0) {
                waiting.splice(pageView, 0, call);
            } else {
                waiting.push(call);
            }
        }
    }

    const storage = (() => {
        try {
            return window.localStorage;
        } catch (e) {
            return null;
        }
    })();
    const reported = () => {
        try {
            return storage ? storage.getItem(KEY) : null;
        } catch (e) {
            return null;
        }
    };
    const remember = (version) => {
        try {
            if (storage) {
                storage.setItem(KEY, version);
            }
        } catch (e) {
            // blocked: a change may be reported once per tab
        }
    };

    const order = json('order');
    if (order && order.id) {
        push(['clearEcommerceCart']);
        addItems(order.items);
        push(['trackEcommerceOrder', String(order.id), order.grandTotal, order.subTotal, order.tax, order.shipping, order.discount]);
        // the cart that became this order is not reported as emptied
        remember('empty');
    }

    let pending = null;
    document.addEventListener('wsc:summary', (event) => {
        const state = event.detail || {};
        const version = String(state.version || '');
        if (version === '' || version === reported() || version === pending) {
            return;
        }
        // nothing reported yet in this browser and the cart is empty: nothing to tell
        if (version === 'empty' && reported() === null) {
            remember(version);
            return;
        }
        const source = document.querySelector('[data-wsc-summary-url]');
        const url = source ? source.dataset.wscSummaryUrl : '';
        if (!url) {
            return;
        }
        pending = version;
        fetch(url + (url.includes('?') ? '&' : '?') + 'analytics=1',
            {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}})
            .then((response) => (response.ok ? response.json() : Promise.reject(response.status)))
            .then((data) => {
                const cart = data.analytics;
                if (!cart || String(data.version) === reported()) {
                    return;
                }
                push(['clearEcommerceCart']);
                addItems(cart.items);
                push(['trackEcommerceCartUpdate', cart.total]);
                remember(String(data.version));
            })
            .catch(() => {
                // next announcement tries again
            })
            .finally(() => {
                pending = null;
            });
    });
})();
