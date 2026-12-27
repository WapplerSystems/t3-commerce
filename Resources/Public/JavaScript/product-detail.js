/*
 * Detail page:
 * - gallery: thumbnails show their image large (button[data-wsc-thumb], works for the variant galleries too);
 * - variant choice (configurable products): one group of swatches per axis. The chosen values pick the variant; its
 *   price, availability and gallery – rendered by the server into <template data-wsc-variant> – replace the
 *   product's. With only a colour chosen, the gallery of that colour is shown already. Options without an available
 *   variant for the other chosen values are marked; the variant goes into the hidden form field. Sending the form
 *   without a complete choice names the missing axes instead.
 * Without JavaScript the gallery shows all images and a select of all variants is used. No inline script (CSP).
 */
(() => {
    'use strict';

    const gallery = document.querySelector('[data-wsc-gallery]');
    if (gallery) {
        gallery.addEventListener('click', (event) => {
            const thumb = event.target.closest('[data-wsc-thumb]');
            const main = gallery.querySelector('[data-wsc-main-image]');
            if (!thumb || !main) {
                return;
            }
            main.removeAttribute('srcset');
            main.setAttribute('src', thumb.dataset.wscThumb);
            gallery.querySelectorAll('[data-wsc-thumb]').forEach((button) => {
                button.setAttribute('aria-pressed', button === thumb ? 'true' : 'false');
            });
        });
    }

    const choice = document.querySelector('[data-wsc-variant-choice]');
    const form = choice && choice.closest('form');
    if (!choice || !form) {
        return;
    }
    const input = form.querySelector('[data-wsc-variant-input]');
    const message = choice.querySelector('[data-wsc-variant-message]');
    const axes = Array.from(choice.querySelectorAll('[data-wsc-axis]'));
    const variants = Array.from(choice.querySelectorAll('template[data-wsc-variant]')).map((template) => ({
        uid: template.dataset.wscVariant,
        options: (template.dataset.wscOptions || '').split(' ').filter(Boolean),
        inStock: template.dataset.wscInStock === '1',
        template,
    }));
    const priceBox = document.querySelector('[data-wsc-detail-price]');
    const stockBox = document.querySelector('[data-wsc-detail-stock]');
    const original = {
        price: priceBox ? priceBox.innerHTML : '',
        stock: stockBox ? stockBox.innerHTML : '',
        gallery: gallery ? gallery.innerHTML : '',
    };
    let galleryOf = '';

    const part = (variant, name) => variant.template.content.querySelector(`[data-part="${name}"]`);
    const put = (box, node, fallback) => {
        if (!box) {
            return;
        }
        if (node) {
            box.replaceChildren(...node.cloneNode(true).childNodes);
        } else {
            box.innerHTML = fallback;
        }
    };
    const chosenValues = () => axes.map((axis) => {
        const checked = axis.querySelector('input:checked');
        return checked ? checked.value : null;
    });
    const matching = (values) => variants.filter((variant) => values.every((value) => value === null || variant.options.includes(value)));

    const update = () => {
        const values = chosenValues();
        axes.forEach((axis, index) => {
            const checked = axis.querySelector('input:checked');
            axis.querySelector('[data-wsc-axis-value]').textContent = checked ? ': ' + checked.dataset.wscLabel : '';
            axis.querySelectorAll('input').forEach((radio) => {
                const test = values.slice();
                test[index] = radio.value;
                radio.closest('.wsc-axis__option').classList.toggle('is-unavailable', !matching(test).some((v) => v.inStock));
            });
        });

        const complete = values.every((value) => value !== null);
        const exact = complete ? (matching(values)[0] || null) : null;

        // gallery: the chosen variant's, or – with a colour but no size yet – the first fitting one with images
        const withImages = exact && part(exact, 'gallery')
            ? exact
            : (values.some((value) => value !== null) ? matching(values).find((v) => part(v, 'gallery')) : null);
        const key = withImages ? withImages.uid : '';
        if (gallery && key !== galleryOf) {
            put(gallery, withImages ? part(withImages, 'gallery') : null, original.gallery);
            galleryOf = key;
        }
        put(priceBox, exact ? part(exact, 'price') : null, original.price);
        put(stockBox, exact ? part(exact, 'stock') : null, original.stock);
        // converted display currencies and the like follow new price elements
        document.dispatchEvent(new CustomEvent('wsc:prices-changed'));

        input.value = exact && exact.inStock ? exact.uid : '';
        const unavailable = complete && !(exact && exact.inStock);
        message.textContent = unavailable ? choice.dataset.wscTextUnavailable : '';
        message.hidden = !unavailable;
    };

    // an axis with a single value needs no choice
    axes.forEach((axis) => {
        const radios = axis.querySelectorAll('input');
        if (radios.length === 1) {
            radios[0].checked = true;
        }
    });
    choice.addEventListener('change', update);
    choice.hidden = false;
    update();

    // capture: runs before other submit handlers (mini cart drawer) and stops them on an incomplete choice
    form.addEventListener('submit', (event) => {
        if (input.value !== '') {
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        const missing = axes.filter((axis) => !axis.querySelector('input:checked'));
        if (missing.length > 0) {
            const names = missing.map((axis) => axis.querySelector('legend').firstChild.textContent.trim());
            message.textContent = choice.dataset.wscTextChoose.replace('%s', names.join(', '));
            // into the middle of the screen: focus() alone may leave the axis under a sticky header and the message
            // below it out of view
            missing[0].scrollIntoView({ block: 'center', behavior: 'smooth' });
            missing[0].querySelector('input').focus({ preventScroll: true });
        } else {
            message.textContent = choice.dataset.wscTextUnavailable;
        }
        message.hidden = false;
    }, true);
})();
