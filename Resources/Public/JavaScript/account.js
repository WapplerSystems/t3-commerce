/* ws_commerce customer account: forms with data-wsc-confirm ask before they are sent (delete an address). */
(() => {
    'use strict';
    document.querySelectorAll('form[data-wsc-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.wscConfirm)) {
                event.preventDefault();
            }
        });
    });
})();
