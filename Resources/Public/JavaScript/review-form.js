/*
 * ws_commerce: "write a review" on the detail page. The form differs per visitor (login, buyers only, already
 * reviewed, name), so the cached page holds only a slot; the form (page type 1797440, a page of its own) is loaded
 * when the reviews come into view, its scripts with it, and sent in the background: with errors it comes back with its messages, on success the page follows the
 * redirect to #reviews and the reloaded slot shows the thank-you note. No inline script (CSP).
 */
(() => {
    'use strict';

    const load = async (slot, url, init) => {
        try {
            const response = await fetch(url, Object.assign({ credentials: 'same-origin', headers: { Accept: 'text/html' } }, init || {}));
            if (response.redirected) {
                // saved: the product page with the thank-you note (the hash is lost in fetch, add it again)
                const target = new URL(response.url);
                target.hash = 'reviews';
                if (target.href.split('#')[0] === window.location.href.split('#')[0]) {
                    window.location.hash = 'reviews';
                    window.location.reload();
                } else {
                    window.location.assign(target.href);
                }
                return;
            }
            // a whole document (page type 1797440): its body into the slot, its scripts once into this page – the form's
            // own scripts (spam shield, conditions) pick up a form added later
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            page.querySelectorAll('script[src]').forEach((script) => {
                const src = new URL(script.getAttribute('src'), response.url).href;
                if (![...document.scripts].some((existing) => existing.src === src)) {
                    const copy = document.createElement('script');
                    copy.src = src;
                    copy.defer = true;
                    document.head.appendChild(copy);
                }
            });
            page.body.querySelectorAll('script[src]').forEach((script) => script.remove());
            slot.replaceChildren(...page.body.childNodes);
            const form = slot.querySelector('form');
            if (form) {
                if (init) {
                    // sent with errors: keep the form open and show the first message
                    const details = slot.querySelector('details');
                    if (details) {
                        details.open = true;
                    }
                    const invalid = form.querySelector('[aria-invalid="true"], .error, .has-error');
                    (invalid || form).scrollIntoView({ block: 'center' });
                }
                form.addEventListener('submit', (event) => {
                    event.preventDefault();
                    const button = form.querySelector('[type="submit"]');
                    if (button) {
                        button.disabled = true;
                    }
                    // read the fields after the other submit listeners ran: the form's spam shield writes its fill time
                    // and response there, and this listener was added before its script was loaded
                    // with the pressed button: EXT:form tells a submission (and the step) by its name
                    const submitter = event.submitter && event.submitter.form === form ? event.submitter : form.querySelector('[type="submit"][name]');
                    setTimeout(() => {
                        const data = new FormData(form);
                        if (submitter && submitter.name && !data.has(submitter.name)) {
                            data.append(submitter.name, submitter.value);
                        }
                        load(slot, form.action, { method: 'POST', body: data });
                    }, 0);
                });
            }
        } catch (error) {
            // network error: offer the form page itself
            slot.innerHTML = '';
            const link = document.createElement('a');
            link.href = url;
            link.className = 'wsc-button wsc-button--secondary';
            link.textContent = slot.dataset.wscReviewLabel || url;
            slot.appendChild(link);
        }
    };

    document.querySelectorAll('[data-wsc-review-form]').forEach((slot) => {
        const url = slot.dataset.wscReviewForm;
        if (!url || !window.fetch) {
            return;
        }
        if (!('IntersectionObserver' in window) || window.location.hash === '#reviews') {
            load(slot, url);
            return;
        }
        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                observer.disconnect();
                load(slot, url);
            }
        }, { rootMargin: '400px' });
        observer.observe(slot);
    });
})();
