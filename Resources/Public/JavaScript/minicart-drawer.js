/*
 * Mini cart as drawer (site setting commerce.miniCart.drawer):
 * - a click on the mini cart opens a modal <dialog> at the side with the cart lines from the summary endpoint
 *   (&lines=1); Ctrl/Cmd/Shift/middle click still open the cart page;
 * - "Add to cart" on the product page (form.wsc-buy) stays on the page: the form is sent in the background, then the
 *   drawer opens with the notices of that change ("added", "only 3 in stock") – the cart page would have shown them;
 * - the markup comes from <template data-wsc-drawer-template> of the mini cart component (translatable, overridable),
 *   this script only fills in lines and numbers, as text, never as HTML.
 * Esc, the close button and a click beside the panel close it; focus returns to where it came from. Without
 * JavaScript or <dialog> everything works as links and forms. No inline script (CSP).
 */
(() => {
    'use strict';

    const triggers = Array.from(document.querySelectorAll('[data-wsc-minicart][data-wsc-drawer]'));
    const template = document.querySelector('template[data-wsc-drawer-template]');
    if (triggers.length === 0 || !template || typeof HTMLDialogElement !== 'function') {
        return;
    }
    const summaryUrl = triggers[0].dataset.wscSummaryUrl;
    const dialog = template.content.firstElementChild.cloneNode(true);
    document.body.append(dialog);
    const linesList = dialog.querySelector('[data-wsc-drawer-lines]');
    const lineTemplate = dialog.querySelector('template[data-wsc-drawer-line]');
    const notices = dialog.querySelector('[data-wsc-drawer-notices]');
    const empty = dialog.querySelector('[data-wsc-drawer-empty]');
    const foot = dialog.querySelector('[data-wsc-drawer-foot]');
    const subtotal = dialog.querySelector('[data-wsc-drawer-subtotal]');
    let opener = null;

    const fill = (data) => {
        notices.replaceChildren(...(data.notices || []).map((notice) => {
            const p = document.createElement('p');
            p.className = 'wsc-drawer__notice wsc-drawer__notice--' + notice.type;
            p.textContent = notice.text;
            return p;
        }));
        linesList.replaceChildren(...(data.lines || []).map((line) => {
            const item = lineTemplate.content.firstElementChild.cloneNode(true);
            const name = item.querySelector('.wsc-drawer__name');
            const imageLink = item.querySelector('.wsc-drawer__image');
            const image = imageLink.querySelector('img');
            name.textContent = line.title;
            if (line.url) {
                name.href = line.url;
                imageLink.href = line.url;
            } else {
                name.removeAttribute('href');
                imageLink.removeAttribute('href');
            }
            if (line.image) {
                image.src = line.image;
            } else {
                image.remove();
                imageLink.classList.add('wsc-drawer__image--placeholder');
            }
            item.querySelector('.wsc-drawer__variant').textContent = line.variant;
            const qty = item.querySelector('.wsc-drawer__qty');
            qty.textContent = (qty.dataset.textTemplate || '%s').replace('%s', String(line.quantity));
            item.querySelector('.wsc-drawer__total').textContent = line.total;
            return item;
        }));
        const hasLines = (data.lines || []).length > 0;
        empty.hidden = hasLines;
        foot.hidden = !hasLines;
        subtotal.textContent = data.subtotalFormatted || '';
    };

    const open = (withNotices) => fetch(summaryUrl + (summaryUrl.includes('?') ? '&' : '?') + 'lines=1' + (withNotices ? '&notices=1' : ''),
        {credentials: 'same-origin', cache: 'no-store', headers: {Accept: 'application/json'}})
        .then((response) => (response.ok ? response.json() : Promise.reject(response.status)))
        .then((data) => {
            fill(data);
            if (!dialog.open) {
                dialog.showModal();
            }
            // header badges, other tabs (cart-sync.js)
            document.dispatchEvent(new CustomEvent('wsc:cart-refresh'));
        });

    triggers.forEach((trigger) => {
        trigger.addEventListener('click', (event) => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            event.preventDefault();
            opener = trigger;
            open(false).catch(() => { window.location.href = trigger.href; });
        });
    });

    document.querySelectorAll('form.wsc-buy').forEach((form) => {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const button = event.submitter || form.querySelector('button[type="submit"]');
            const body = event.submitter ? new FormData(form, event.submitter) : new FormData(form);
            if (button) {
                button.disabled = true;
            }
            // redirect "manual": the cart page must not be rendered – it would take the notices the drawer shows
            fetch(form.action, {method: 'POST', body, credentials: 'same-origin', redirect: 'manual'})
                .then(() => {
                    opener = button;
                    return open(true);
                })
                .catch(() => form.submit())
                .finally(() => {
                    if (button) {
                        button.disabled = false;
                    }
                });
        });
    });

    dialog.querySelector('[data-wsc-drawer-close]').addEventListener('click', () => dialog.close());
    // a click on the backdrop (outside the panel) closes it
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });
    dialog.addEventListener('close', () => {
        if (opener && document.contains(opener)) {
            opener.focus();
        }
    });
})();
