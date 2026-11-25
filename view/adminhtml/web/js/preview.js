define([], function () {
    'use strict';
    return function (config, form) {
        const pages = form.elements.page_id;
        const field = form.elements.field;
        const frame = form.querySelector('iframe');
        const status = form.querySelector('[role=status]');
        let previous;
        function highlight() {
            previous?.style.removeProperty('outline');
            previous = null;
            const matches = frame.contentDocument?.querySelectorAll('main .page-title') || [];
            if (field.value !== 'content_heading' || matches.length !== 1) {
                status.textContent = 'Use the field list for fields without a unique visible storefront target.';
                return;
            }
            previous = matches[0];
            previous.style.outline = '3px solid #157347';
            previous.scrollIntoView({block: 'nearest'});
            status.textContent = 'Highlighted the storefront heading.';
        }
        function load() {
            const url = pages.selectedOptions[0]?.dataset.url;
            if (!url || new URL(url, location.href).origin !== location.origin) {
                frame.removeAttribute('src');
                status.textContent = 'Select a page with a single same-origin storefront destination.';
                return;
            }
            frame.src = url;
        }
        pages.addEventListener('change', load);
        field.addEventListener('change', highlight);
        frame.addEventListener('load', highlight);
        load();
    };
});
