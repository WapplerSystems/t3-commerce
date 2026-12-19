/**
 * Product search:
 * - a changed filter or sort order submits the form at once (the button stays for keyboard users and works without
 *   JavaScript); on small screens the filters start folded while none is active, so the results come first;
 * - suggestions while typing (ARIA combobox with listbox): products open their page, categories narrow the search.
 *   Arrow keys move through the list, Enter opens, Escape closes; the number of suggestions is announced.
 */
for (const form of document.querySelectorAll('[data-wsc-search]')) {
    // on the document: the sort select stands outside the form (form="…"), its change does not bubble through it
    document.addEventListener('change', (event) => {
        const field = event.target;
        if (field instanceof HTMLElement && field.hasAttribute('data-wsc-autosubmit') && field.form === form) {
            form.requestSubmit();
        }
    });
    const facets = form.querySelector('.wsc-facets');
    if (facets && window.matchMedia('(max-width: 47.99em)').matches && !facets.querySelector('input:checked')) {
        facets.open = false;
    }

    const input = form.querySelector('[data-wsc-suggest]');
    const list = form.querySelector('.wsc-suggest__list');
    const status = form.querySelector('[data-wsc-suggest-status]');
    if (!input || !list) {
        continue;
    }
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', list.id);

    let timer = 0;
    let controller = null;
    let active = -1;
    const options = () => Array.from(list.querySelectorAll('[role="option"]'));

    const close = () => {
        list.hidden = true;
        list.replaceChildren();
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
        active = -1;
    };
    const activate = (index) => {
        const all = options();
        all.forEach((option, i) => option.setAttribute('aria-selected', i === index ? 'true' : 'false'));
        active = index;
        if (index >= 0 && all[index]) {
            input.setAttribute('aria-activedescendant', all[index].id);
            all[index].scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    };
    const categoryUrl = (uid) => {
        const url = new URL(form.action, window.location.href);
        url.searchParams.set('tx_wscommerce_productsearch[q]', input.value.trim());
        url.searchParams.append('tx_wscommerce_productsearch[c][]', String(uid));
        return url.toString();
    };
    const heading = (text) => {
        const li = document.createElement('li');
        li.className = 'wsc-suggest__heading';
        li.setAttribute('role', 'presentation');
        li.textContent = text;
        return li;
    };
    const option = (id, url, title, extra) => {
        const li = document.createElement('li');
        li.id = id;
        li.className = 'wsc-suggest__option';
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        li.dataset.url = url;
        const name = document.createElement('span');
        name.className = 'wsc-suggest__title';
        name.textContent = title;
        li.append(name);
        if (extra) {
            const meta = document.createElement('span');
            meta.className = 'wsc-suggest__meta';
            meta.textContent = extra;
            li.append(meta);
        }
        // mousedown: before the input loses the focus
        li.addEventListener('mousedown', (event) => {
            event.preventDefault();
            window.location.href = url;
        });
        return li;
    };
    const render = (data) => {
        list.replaceChildren();
        const products = (data.products || []).filter((p) => p.url);
        const categories = data.categories || [];
        if (products.length) {
            list.append(heading(input.dataset.wscSuggestProducts));
            products.forEach((p, i) => list.append(option('wsc-suggest-p' + i, p.url, p.title, p.price)));
        }
        if (categories.length) {
            list.append(heading(input.dataset.wscSuggestCategories));
            categories.forEach((c, i) => list.append(option('wsc-suggest-c' + i, categoryUrl(c.uid), c.label, '(' + c.count + ')')));
        }
        const count = products.length + categories.length;
        if (status) {
            status.textContent = count ? input.dataset.wscSuggestCount.replace('%s', String(count)) : '';
        }
        if (!count) {
            close();
            return;
        }
        list.hidden = false;
        input.setAttribute('aria-expanded', 'true');
        active = -1;
    };
    const load = () => {
        const text = input.value.trim();
        if (text.length < 2) {
            close();
            return;
        }
        controller?.abort();
        controller = new AbortController();
        const url = new URL(input.dataset.wscSuggest, window.location.href);
        url.searchParams.set('q', text);
        fetch(url, { signal: controller.signal, credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? response.json() : { products: [], categories: [] }))
            .then((data) => { if (input.value.trim() === text) { render(data); } })
            .catch(() => {});
    };

    input.addEventListener('input', () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(load, 200);
    });
    input.addEventListener('keydown', (event) => {
        const all = options();
        if (event.key === 'ArrowDown' && !list.hidden) {
            event.preventDefault();
            activate(Math.min(active + 1, all.length - 1));
        } else if (event.key === 'ArrowUp' && !list.hidden) {
            event.preventDefault();
            activate(Math.max(active - 1, -1));
        } else if (event.key === 'Enter' && active >= 0 && all[active]) {
            event.preventDefault();
            window.location.href = all[active].dataset.url;
        } else if (event.key === 'Escape' && !list.hidden) {
            event.preventDefault();
            close();
        }
    });
    input.addEventListener('blur', () => window.setTimeout(close, 150));
}
