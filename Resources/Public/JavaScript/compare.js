/*
 * "Compare" without leaving the page (Magento: add to compare):
 * - the form (form.wsc-compare-add) is sent in the background, a short notice says so and links to the comparison;
 * - buttons of products already in the comparison read "In the comparison" and open the compare page;
 * - the compare list comes from the summary endpoint (cart-sync.js, event wsc:summary; at start from its cache).
 * Without JavaScript the form posts to the compare page as before. No inline script (CSP).
 */
(() => {
    'use strict';

    const forms = Array.from(document.querySelectorAll('form.wsc-compare-add'));
    if (forms.length === 0) {
        return;
    }
    let list = [];
    let toast = null;
    let timer = 0;

    const mark = () => {
        forms.forEach((form) => {
            const inList = list.includes(Number(form.dataset.wscCompareProduct));
            form.classList.toggle('is-in-list', inList);
            form.querySelector('button').setAttribute('aria-pressed', inList ? 'true' : 'false');
            const label = form.querySelector('[data-wsc-compare-label]');
            if (label) {
                if (label.dataset.wscDefault === undefined) {
                    label.dataset.wscDefault = label.textContent;
                }
                label.textContent = inList ? form.dataset.wscTextInList : label.dataset.wscDefault;
            }
        });
    };

    const notify = (form) => {
        if (!toast) {
            toast = document.createElement('div');
            toast.className = 'wsc-toast';
            toast.setAttribute('role', 'status');
            document.body.append(toast);
        }
        const text = document.createElement('span');
        text.textContent = form.dataset.wscTextAdded;
        const link = document.createElement('a');
        link.href = form.dataset.wscCompareUrl;
        link.textContent = form.dataset.wscTextNow;
        toast.replaceChildren(text, ' ', link);
        toast.hidden = false;
        window.clearTimeout(timer);
        timer = window.setTimeout(() => { toast.hidden = true; }, 6000);
    };

    // the cached summary of cart-sync.js, before the endpoint answers
    try {
        const cached = JSON.parse(window.localStorage.getItem('wsc-cart') || 'null');
        if (cached && Array.isArray(cached.compare)) {
            list = cached.compare;
        }
    } catch (e) {
        // storage blocked: the endpoint tells
    }
    mark();
    document.addEventListener('wsc:summary', (event) => {
        if (Array.isArray(event.detail.compare)) {
            list = event.detail.compare;
            mark();
        }
    });

    forms.forEach((form) => {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            if (form.classList.contains('is-in-list')) {
                window.location.href = form.dataset.wscCompareUrl;
                return;
            }
            const button = form.querySelector('button');
            button.disabled = true;
            // redirect "manual": the compare page need not be rendered; its cookie comes with this answer
            fetch(form.action, {method: 'POST', body: new FormData(form), credentials: 'same-origin', redirect: 'manual'})
                .then(() => {
                    list = list.concat(Number(form.dataset.wscCompareProduct));
                    mark();
                    notify(form);
                    // header badge and the other tabs
                    document.dispatchEvent(new CustomEvent('wsc:cart-refresh'));
                })
                .catch(() => form.submit())
                .finally(() => { button.disabled = false; });
        });
    });
})();
