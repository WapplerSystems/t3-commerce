/**
 * Product search: a changed filter or sort order submits the form at once (the button stays for keyboard users and
 * works without JavaScript). On small screens the filters start folded while none is active, so the results come first.
 */
for (const form of document.querySelectorAll('[data-wsc-search]')) {
    form.addEventListener('change', (event) => {
        if (event.target instanceof HTMLElement && event.target.hasAttribute('data-wsc-autosubmit')) {
            form.requestSubmit();
        }
    });
    const facets = form.querySelector('.wsc-facets');
    if (facets && window.matchMedia('(max-width: 47.99em)').matches && !facets.querySelector('input:checked')) {
        facets.open = false;
    }
}
