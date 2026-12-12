/*
 * ws_commerce: product alert form of the detail page ("back in stock", "price drops").
 * Sends the form in the background and shows the answer under it; without JavaScript the form posts normally and a
 * small page answers. No inline script (CSP).
 */
(() => {
    'use strict';

    document.querySelectorAll('form[data-wsc-alert]').forEach((form) => {
        const result = form.querySelector('.wsc-alert__result');
        form.addEventListener('submit', async (event) => {
            if (!window.fetch || !result) {
                return;
            }
            event.preventDefault();
            const button = form.querySelector('button[type="submit"]');
            if (button) {
                button.disabled = true;
            }
            try {
                const response = await fetch(form.action, {
                    method: 'POST',
                    body: new FormData(form),
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const data = await response.json();
                result.textContent = data.message || '';
                result.classList.toggle('wsc-alert__result--error', !response.ok);
                result.hidden = false;
                if (response.ok) {
                    form.querySelector('input[name="email"]').value = '';
                }
            } catch (e) {
                // network problem: send the form the normal way
                form.submit();
                return;
            } finally {
                if (button) {
                    button.disabled = false;
                }
            }
        });
    });
})();
