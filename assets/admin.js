(() => {
    'use strict';
    const app = document.querySelector('.q-app');
    if (!app) return;
    const items = app.querySelector('#q-items');
    if (items) {
        const add = app.querySelector('#q-add');
        const modelSelect = app.querySelector('#q-model');
        let sequence = 0;
        function applyModel(row) {
            const model = modelSelect.querySelector('input:checked');
            const rate = row.querySelector('[data-key="rate"]');
            if (!rate.dataset.edited) rate.value = model.dataset.rate;
            row.querySelector('.q-item-label').textContent = model.dataset.label;
            const extra = row.querySelector('.q-extra-fields');
            for (const field of extra.querySelectorAll('input')) row.extraValues[field.dataset.column] = field.value;
            extra.replaceChildren();
            for (const [key, caption] of Object.entries(JSON.parse(model.dataset.extra))) {
                const label = document.createElement('label');
                label.textContent = caption;
                const field = document.createElement('input');
                field.name = 'rows[' + row.dataset.index + '][extra][' + key + ']';
                field.dataset.column = key;
                field.maxLength = 100;
                field.value = row.extraValues[key] || '';
                label.append(field);
                extra.append(label);
            }
        }
        function toggleInvoiceTexts() {
            const options=modelSelect.querySelector('input:checked').dataset;
            for(const input of app.querySelectorAll('#q-import-texts input')) {
                input.disabled=options[input.name]!=='1';
                input.closest('label').hidden=input.disabled;
            }
        }
        toggleInvoiceTexts();
        modelSelect.addEventListener('change', () => {
            toggleInvoiceTexts();
            for (const row of items.children) applyModel(row);
            update();
        });
        function update() {
            let total = 0;
            let valid = true;
            for (const row of items.children) {
                const values = ['qty', 'price', 'rate'].map(key => {
                    const field = row.querySelector('[data-key="' + key + '"]');
                    const value = field.value.trim().replace(',', '.').replace('−','-');
                    const pattern = key === 'price' ? /^-?\d{1,8}(\.\d{1,2})?$/ : /^\d{1,8}(\.\d{1,2})?$/;
                    if (!pattern.test(value)) valid = false;
                    return Math.round(100 * Number(value));
                });
                const [qty, price, rate] = values;
                const sign = Math.sign(price);
                const amount = Math.round(qty * Math.abs(price) / 100);
                const included = row.querySelector('[data-key=included]').checked;
                row.querySelector('.q-price-label').textContent = included ? 'Prix unitaire TTC' : 'Prix unitaire HT';
                if (qty <= 0 || qty > 9999999 || Math.abs(price) > 999999999 || rate > 10000 || amount > 99999999999) valid = false;
                total += sign * (included ? amount : amount + Math.round(amount * rate / 10000));
                row.querySelector('button').disabled = items.children.length === 1;
            }
            if (total > 99999999999) valid = false;
            items.querySelector('[data-key=price]').setCustomValidity(valid && total <= 0 ? 'Le total à payer doit être supérieur à zéro.' : '');
            add.disabled = items.children.length >= 60;
            app.querySelector('#q-total').textContent = valid ? 'CHF ' + (total / 100).toFixed(2) : 'À compléter';
        }
        function addRow(saved) {
            const row = app.querySelector('#q-item').content.firstElementChild.cloneNode(true);
            for (const field of row.querySelectorAll('[data-key]')) field.name = 'rows[' + sequence + '][' + field.dataset.key + ']';
            row.dataset.index = sequence++;
            row.extraValues = saved?.extra || {};
            if (saved) {
                for (const field of row.querySelectorAll('[data-key]')) {
                    const key = field.dataset.key;
                    if (key === 'included') field.checked = !!saved.included;
                    else field.value = saved[key];
                }
                row.querySelector('[data-key=rate]').dataset.edited = '1';
            }
            applyModel(row);
            row.querySelector('button').addEventListener('click', () => { row.remove(); update(); items.dispatchEvent(new Event('change',{bubbles:true})); add.focus(); });
            items.append(row);
            update();
            return row;
        }
        items.addEventListener('input', event => {
            if (event.target.dataset.key === 'rate') event.target.dataset.edited = '1';
            update();
        });
        add.addEventListener('click', () => {
            addRow().querySelector('input').focus();
            items.dispatchEvent(new Event('change',{bubbles:true}));
        });
        const savedRows = JSON.parse(items.dataset.rows);
        if (savedRows.length) savedRows.forEach(addRow);
        else addRow();
    }

    const frame = app.querySelector('#q-preview');
    if (!frame) return;
    const form = app.querySelector('.q-form');
    const status = app.querySelector('#q-preview-status');
    const open = app.querySelector('#q-open');
    const columns = app.querySelector('#q-columns');
    const addColumn = app.querySelector('#q-add-column');
    let timer, controller, blobUrl;
    function syncColumns() {
        const rows = Array.from(columns.children);
        addColumn.disabled = columns.querySelectorAll('[data-remove-column]').length >= Number(addColumn.dataset.max);
        form.elements.order.value = rows.map(r => r.dataset.column).join(',');
        rows.forEach((row, i) => {
            row.querySelector('[data-move="-1"]').disabled = i === 0;
            row.querySelector('[data-move="1"]').disabled = i === rows.length - 1;
        });
    }
    async function preview() {
        if (!form.checkValidity()) { status.textContent = 'Complète les champs pour actualiser l’aperçu.'; return; }
        controller = new AbortController();
        const signal = controller.signal;
        const body = new FormData(form);
        body.set('mode','preview');
        try {
            const response = await fetch(form.getAttribute('action'), {method:'POST', credentials:'same-origin',body,signal});
            if (!response.ok || !response.headers.get('Content-Type')?.includes('application/pdf')) {
                const html = new DOMParser().parseFromString(await response.text(),'text/html');
                throw new Error(html.querySelector('.wp-die-message')?.textContent || 'Impossible de générer l’aperçu.');
            }
            const blob = await response.blob();
            if (signal.aborted) return;
            const old = blobUrl;
            blobUrl = URL.createObjectURL(blob);
            frame.src = blobUrl + '#toolbar=0&navpanes=0&view=FitH';
            open.href = blobUrl; open.hidden = false;
            status.textContent = 'Aperçu à jour';
            if (old) URL.revokeObjectURL(old);
        } catch (error) {
            if (!signal.aborted) status.textContent = error.message;
        }
    }
    function schedule() {
        clearTimeout(timer); controller?.abort();
        status.textContent = 'Actualisation…';
        timer = setTimeout(preview, 350);
    }
    addColumn.addEventListener('click', () => {
        const row = app.querySelector('#q-new-column').content.firstElementChild.cloneNode(true);
        const bytes = crypto.getRandomValues(new Uint8Array(6));
        const key = 'extra_' + Array.from(bytes, b => b.toString(16).padStart(2,'0')).join('');
        row.dataset.column = key;
        const field = row.querySelector('input');
        field.name = 'labels[' + key + ']';
        field.value = 'Nouvelle colonne';
        columns.append(row);
        field.focus(); field.select();
        syncColumns(); schedule();
    });
    columns.addEventListener('click', event => {
        if (event.target.closest('[data-remove-column]')) {
            event.target.closest('[data-column]').remove();
            syncColumns(); schedule(); addColumn.focus();
            return;
        }
        const button = event.target.closest('[data-move]');
        if (!button) return;
        const row = button.closest('[data-column]');
        if (button.dataset.move === '-1' && row.previousElementSibling) columns.insertBefore(row, row.previousElementSibling);
        if (button.dataset.move === '1' && row.nextElementSibling) columns.insertBefore(row.nextElementSibling, row);
        syncColumns(); schedule();
    });
    form.addEventListener('input', event => {
        if (event.target.type === 'range') event.target.parentElement.querySelector('output').value = event.target.value + ' ' + event.target.dataset.unit;
        schedule();
    });
    form.addEventListener('change', schedule);
    window.addEventListener('pagehide', () => { controller?.abort(); if (blobUrl) URL.revokeObjectURL(blobUrl); });
    syncColumns(); schedule();
})();
