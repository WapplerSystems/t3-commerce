/*
 * ws_commerce: keeps the cart in sync across all open windows and tabs of the browser.
 *
 * - The cart page carries the state it was rendered with (data-wsc-version, count, subtotal) and announces it.
 * - Transport: localStorage key "wsc-cart" (the "storage" event reaches every other tab, and the value doubles as
 *   cache for the mini cart); BroadcastChannel only when localStorage is blocked (private mode).
 * - Other tabs update their mini carts; a cart page with an older version reloads its content in place, unless
 *   quantities there were edited and not saved – then it only shows a hint with a reload button.
 * - When a tab becomes visible again (or comes back from the back/forward cache) it asks the summary endpoint:
 *   that also catches changes made on another device of the same customer.
 * No polling, no inline script (CSP). Without JavaScript everything works through the forms.
 */
(() => {
    'use strict';

    const KEY = 'wsc-cart';
    const MAX_AGE = 5 * 60 * 1000; // a cached summary older than this is fetched again on page load
    const MIN_INTERVAL = 10 * 1000; // at most one request per tab and 10 s when switching tabs

    const page = document.querySelector('[data-wsc-cart-page]');
    const anyMini = document.querySelector('[data-wsc-minicart]');
    const summaryUrl = (page || anyMini || {dataset: {}}).dataset.wscSummaryUrl;
    if (!summaryUrl) {
        return;
    }

    const storage = (() => {
        try {
            window.localStorage.setItem('__wsc', '1');
            window.localStorage.removeItem('__wsc');
            return window.localStorage;
        } catch (e) {
            return null;
        }
    })();
    let channel = null;
    if (!storage && 'BroadcastChannel' in window) {
        channel = new BroadcastChannel(KEY);
    }

    let lastFetch = 0;
    let refreshing = null;

    const read = () => {
        if (!storage) {
            return null;
        }
        try {
            return JSON.parse(storage.getItem(KEY));
        } catch (e) {
            return null;
        }
    };

    const publish = (state) => {
        if (storage) {
            try {
                storage.setItem(KEY, JSON.stringify(state));
            } catch (e) {
                // quota or blocked: the other tabs catch up when they become visible
            }
        } else if (channel) {
            channel.postMessage(state);
        }
    };

    const renderMinis = (state) => {
        document.querySelectorAll('[data-wsc-minicart]').forEach((mini) => {
            const count = mini.querySelector('[data-wsc-cart-count]');
            const text = mini.querySelector('[data-wsc-cart-text]');
            if (count) {
                count.textContent = String(state.count);
                count.hidden = state.count === 0;
            }
            if (text) {
                text.textContent = state.count > 0
                    ? (mini.dataset.wscTextTemplate || '').replace('__COUNT__', String(state.count)).replace('__SUBTOTAL__', state.subtotalFormatted)
                    : (mini.dataset.wscEmptyText || '');
            }
        });
    };

    const isDirty = () => Array.from(page.querySelectorAll('input[type="number"]'))
        .some((input) => input.value !== input.defaultValue);

    const announce = (message) => {
        const live = document.querySelector('[data-wsc-cart-live]');
        if (live && message) {
            live.textContent = '';
            window.setTimeout(() => { live.textContent = message; }, 50);
        }
    };

    const bindPage = () => {
        const reload = page.querySelector('[data-wsc-cart-reload]');
        if (reload) {
            reload.addEventListener('click', () => window.location.reload());
        }
    };

    const refreshPage = () => {
        if (refreshing) {
            return refreshing;
        }
        if (isDirty()) {
            const conflict = page.querySelector('[data-wsc-cart-conflict]');
            if (conflict) {
                conflict.hidden = false;
            }
            return Promise.resolve();
        }
        refreshing = fetch(window.location.href, {credentials: 'same-origin', cache: 'no-store'})
            .then((response) => (response.ok ? response.text() : Promise.reject(response.status)))
            .then((html) => {
                const fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-wsc-cart-page]');
                if (!fresh || isDirty()) {
                    return;
                }
                const focusedId = page.contains(document.activeElement) ? document.activeElement.id : '';
                const scroll = window.scrollY;
                // same-origin page of this site, rendered and escaped by the server
                page.innerHTML = fresh.innerHTML;
                ['data-wsc-version', 'data-wsc-count', 'data-wsc-subtotal'].forEach((name) => page.setAttribute(name, fresh.getAttribute(name) || ''));
                bindPage();
                // displaying the cart may have repaired it (sold out, removed product): pass the new state on
                publish({
                    version: page.dataset.wscVersion,
                    count: Number(page.dataset.wscCount || 0),
                    subtotalFormatted: page.dataset.wscSubtotal || '',
                    url: summaryUrl,
                    at: Date.now(),
                });
                if (focusedId && document.getElementById(focusedId)) {
                    document.getElementById(focusedId).focus({preventScroll: true});
                }
                window.scrollTo(0, scroll);
                announce(page.dataset.wscUpdatedText);
            })
            .catch(() => {})
            .finally(() => { refreshing = null; });
        return refreshing;
    };

    const receive = (state) => {
        if (!state || !state.version) {
            return;
        }
        if (state.url !== summaryUrl) {
            // other language: numbers are formatted differently, ask in our own language
            sync(true);
            return;
        }
        renderMinis(state);
        if (page && state.version !== page.dataset.wscVersion) {
            refreshPage();
        }
    };

    const sync = (force) => {
        if (!force && Date.now() - lastFetch < MIN_INTERVAL) {
            return;
        }
        lastFetch = Date.now();
        fetch(summaryUrl, {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}})
            .then((response) => (response.ok ? response.json() : Promise.reject(response.status)))
            .then((summary) => {
                const state = Object.assign(summary, {url: summaryUrl, at: Date.now()});
                renderMinis(state);
                if (page && state.version !== page.dataset.wscVersion) {
                    refreshPage();
                }
                // also with an unchanged version: renews the cache age; other tabs see the same version and do nothing
                publish(state);
            })
            .catch(() => {});
    };

    if (storage) {
        window.addEventListener('storage', (event) => {
            if (event.key === KEY && event.newValue) {
                try {
                    receive(JSON.parse(event.newValue));
                } catch (e) {
                    // ignore foreign or broken values
                }
            }
        });
    } else if (channel) {
        channel.addEventListener('message', (event) => receive(event.data));
    }

    if (page) {
        bindPage();
        // the cart page is the truth right after a change (add/update/remove redirect here): tell the others
        const state = {
            version: page.dataset.wscVersion,
            count: Number(page.dataset.wscCount || 0),
            subtotalFormatted: page.dataset.wscSubtotal || '',
            url: summaryUrl,
            at: Date.now(),
        };
        renderMinis(state);
        publish(state);
        lastFetch = Date.now();
    } else {
        const cached = read();
        if (cached && cached.url === summaryUrl) {
            renderMinis(cached);
        }
        if (!cached || cached.url !== summaryUrl || Date.now() - (cached.at || 0) > MAX_AGE) {
            sync(true);
        }
    }

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            sync(false);
        }
    });
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            sync(true);
        }
    });
})();
