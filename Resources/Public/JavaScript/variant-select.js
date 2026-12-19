/*
 * Variant choice of the detail page:
 * - the chosen variant's picture replaces the main image (option data-wsc-image), "please choose" brings the
 *   product's own picture back;
 * - colour swatches (button[data-wsc-swatch]) choose a variant in that colour – the one that keeps the other axis
 *   values (same size) if available, otherwise the first available one – and show which colour is chosen.
 * Without JavaScript the select works as before. No inline script (CSP).
 */
(() => {
    'use strict';

    const options = (option) => (option.dataset.wscOptions || '').split(' ').filter(Boolean);

    document.querySelectorAll('select[data-wsc-variant-select]').forEach((select) => {
        const detail = select.closest('.wsc-detail') || document;
        const main = detail.querySelector('.wsc-detail__image--main');
        const original = main ? {src: main.getAttribute('src'), srcset: main.getAttribute('srcset')} : null;
        const swatches = Array.from(document.querySelectorAll(`[data-wsc-swatch][data-wsc-select="${select.id}"]`));

        const showImage = (src) => {
            if (!main) {
                return;
            }
            const target = src || original.src;
            if (main.getAttribute('src') === target) {
                return;
            }
            main.setAttribute('src', target);
            if (src || !original.srcset) {
                main.removeAttribute('srcset');
            } else {
                main.setAttribute('srcset', original.srcset);
            }
        };

        const update = () => {
            const option = select.selectedOptions[0];
            const chosen = option && option.value !== '' ? options(option) : [];
            showImage(option && option.value !== '' ? option.dataset.wscImage : '');
            swatches.forEach((button) => {
                button.setAttribute('aria-pressed', chosen.includes(button.dataset.wscSwatch) ? 'true' : 'false');
            });
        };

        swatches.forEach((button) => {
            button.addEventListener('click', () => {
                const colour = button.dataset.wscSwatch;
                const current = select.selectedOptions[0];
                const keep = current && current.value !== '' ? options(current).filter((uid) => !swatches.some((s) => s.dataset.wscSwatch === uid)) : [];
                const candidates = Array.from(select.options).filter((o) => o.value !== '' && !o.disabled && options(o).includes(colour));
                const best = candidates.find((o) => keep.every((uid) => options(o).includes(uid))) || candidates[0];
                if (best) {
                    select.value = best.value;
                    select.dispatchEvent(new Event('change', {bubbles: true}));
                } else {
                    // only sold-out variants in this colour: show the picture, the choice stays as it is
                    const any = Array.from(select.options).find((o) => options(o).includes(colour));
                    showImage(any ? any.dataset.wscImage : '');
                }
            });
        });

        select.addEventListener('change', update);
        update();
    });
})();
