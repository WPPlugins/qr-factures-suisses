(() => {
    'use strict';
    const cards = document.querySelectorAll('.q-sheet');
    if (!cards.length) return;
    const readerUrl = new URL('pdf-document.js', document.currentScript.src);
    let library, queue = Promise.resolve(), controller = new AbortController();
    const pending = new Set();
    function stop() { controller.abort(); }
    // WebKit can invalidate the document's origin as soon as navigation begins.
    // Stop the queued thumbnail requests before that point.
    window.addEventListener('submit', event => {
        if (!event.defaultPrevented && !event.target.target) stop();
    });
    window.addEventListener('click', event => {
        if (event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest('a[href]');
        if (link && !link.target && link.pathname.endsWith('/admin.php') && link.href !== location.href) stop();
    });
    window.addEventListener('pagehide', stop);
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        controller = new AbortController();
        for (const card of pending) enqueue(card);
    });
    async function draw(card) {
        const {signal} = controller;
        if (signal.aborted) return;
        const response = await fetch(card.dataset.pdf || card.href, {credentials:'same-origin',signal});
        if (!response.ok) throw new Error('Aperçu indisponible');
        const data = await response.arrayBuffer();
        library ??= import(readerUrl.href);
        const {openDocument} = await library;
        if (signal.aborted) return;
        const loading = openDocument({data});
        try {
            const pdf = await loading.promise;
            const page = await pdf.getPage(1);
            const canvas = card.querySelector('canvas');
            const width = Math.min(900, Math.ceil(card.clientWidth * (window.devicePixelRatio || 1)));
            const viewport = page.getViewport({scale: width / page.getViewport({scale: 1}).width});
            canvas.width = Math.ceil(viewport.width);
            canvas.height = Math.ceil(viewport.height);
            await page.render({canvasContext:canvas.getContext('2d'), canvas, viewport}).promise;
            canvas.hidden = false;
            card.querySelector('span').hidden = true;
            pending.delete(card);
        } finally {
            await loading.destroy();
        }
    }
    function enqueue(card) {
        pending.add(card);
        queue = queue.then(() => draw(card)).catch(() => {
            if (controller.signal.aborted) return;
            pending.delete(card);
            card.querySelector('span').textContent = card.dataset.pdf ? 'Aperçu indisponible' : 'Ouvrir l’aperçu PDF';
        });
    }
    if (!('IntersectionObserver' in window)) { cards.forEach(enqueue); return; }
    const observer = new IntersectionObserver(entries => {
        for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            observer.unobserve(entry.target);
            enqueue(entry.target);
        }
    }, {rootMargin:'240px'});
    cards.forEach(card => observer.observe(card));
})();
