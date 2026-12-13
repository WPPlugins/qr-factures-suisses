(() => {
    'use strict';
    const live = document.querySelector('[data-live-proof]');
    const dialog = document.querySelector('.q-invoice-dialog');
    if (!live && !dialog) return;
    const readerUrl = new URL('pdf-document.js',document.currentScript.src);
    const reader = (live || dialog).querySelector('.q-reader');
    const status = reader.querySelector('[role=status]');
    const sheet = reader.querySelector('.q-reader-page');
    const nav = reader.querySelector('.q-reader-nav');
    let library, loading, pdf, rendering, pageNumber = 1, generation = 0, paint = 0;

    function message(text) { status.textContent = text; }
    function reset() {
        generation++;
        paint++;
        rendering?.cancel();
        rendering = null;
        const old = loading;
        pdf = null; loading = null;
        nav.hidden = true;
        return old?.destroy().catch(() => {});
    }
    function errorMessage(error) {
        sheet.querySelector('canvas').hidden = true;
        nav.hidden = true;
        message(error.message || 'L’aperçu est indisponible.');
    }
    async function renderPage(number) {
        const ticket = ++paint;
        rendering?.cancel();
        const doc = pdf;
        if (!doc) return;
        try {
            const page = await doc.getPage(number);
            if (ticket !== paint) return;
            const width = Math.max(200, Math.min(1750, sheet.clientWidth * Math.min(2,window.devicePixelRatio || 1)));
            const viewport = page.getViewport({scale:width / page.getViewport({scale:1}).width});
            const canvas = document.createElement('canvas');
            canvas.setAttribute('role','img');
            canvas.setAttribute('aria-label','Page '+number+' sur '+doc.numPages);
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);
            rendering = page.render({canvas,canvasContext:canvas.getContext('2d'),viewport});
            await rendering.promise;
            if (ticket !== paint) return;
            sheet.replaceChildren(canvas);
            pageNumber = number;
            nav.hidden = doc.numPages < 2;
            nav.querySelector('.q-page-count').textContent = number+' / '+doc.numPages;
            nav.querySelector('[data-step="-1"]').disabled = number === 1;
            nav.querySelector('[data-step="1"]').disabled = number === doc.numPages;
            message('Aperçu à jour');
        } catch (error) {
            if (ticket === paint) errorMessage(error);
        }
    }
    async function openPdf(source) {
        const closed = reset();
        const ticket = generation;
        try {
            await closed;
            library ??= import(readerUrl.href);
            const {openDocument} = await library;
            if (ticket !== generation) return;
            loading = openDocument(source);
            const doc = await loading.promise;
            if (ticket !== generation) return;
            pdf = doc;
            await renderPage(1);
        } catch (error) {
            if (ticket === generation) errorMessage(error);
        }
    }
    nav.addEventListener('click', event => {
        const button = event.target.closest('[data-step]');
        if (button && !button.disabled) renderPage(pageNumber+Number(button.dataset.step));
    });
    if (dialog) {
        document.addEventListener('click', event => {
            const link = event.target.closest('.q-saved-thumb');
            if (!link || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            dialog.querySelector('h2').textContent = 'Facture '+link.dataset.title;
            dialog.querySelector('[data-pdf-download]').href = link.dataset.download;
            sheet.querySelector('canvas').hidden = true;
            dialog.showModal();
            message('Ouverture du PDF…');
            openPdf({url:link.href});
        });
        dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
        dialog.addEventListener('close',reset);
        window.addEventListener('pagehide',reset);
        return;
    }
    const form = document.querySelector('.q-invoice-editor form');
    let controller, timer, request = 0;
    function schedule() {
        clearTimeout(timer);
        controller?.abort();
        const ticket = ++request;
        // Invalidate any older page rendering while the new form values are being posted.
        reset();
        message('Actualisation…');
        timer = setTimeout(async () => {
            controller = new AbortController();
            const body = new FormData(form);
            body.set('mode','invoice_preview');
            try {
                const response = await fetch(form.getAttribute('action'),{method:'POST',body,credentials:'same-origin',signal:controller.signal});
                if (!response.ok || !response.headers.get('content-type')?.includes('application/pdf')) {
                    const html = new DOMParser().parseFromString(await response.text(),'text/html');
                    throw new Error(html.querySelector('.wp-die-message')?.textContent || 'Impossible de préparer l’aperçu.');
                }
                const bytes = await response.arrayBuffer();
                if (ticket === request) await openPdf({data:bytes});
            } catch (error) {
                if (ticket === request && error.name !== 'AbortError') errorMessage(error);
            }
        },300);
    }
    form.addEventListener('input',schedule);
    form.addEventListener('change',schedule);
    window.addEventListener('pagehide',() => { request++; clearTimeout(timer); controller?.abort(); reset(); });
    window.addEventListener('pageshow',event => { if (event.persisted) schedule(); });
    schedule();
})();
