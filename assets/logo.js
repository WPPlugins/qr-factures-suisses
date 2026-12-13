(() => {
    'use strict';
    const app = document.querySelector('.q-app');
    if (!app) return;
    const url = new URL(location.href);
    const saved = url.searchParams.get('brouillon_enregistre');
    const box = app.querySelector('#q-logo');
    if (!box && !saved) return;

    function openDrafts() {
        return new Promise((resolve, reject) => {
            const request = indexedDB.open('algoria-qr-logo', 1);
            request.onupgradeneeded = () => {
                request.result.createObjectStore('drafts').createIndex('updated', 'updated');
            };
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const db = request.result;
                const store = db.transaction('drafts', 'readwrite').objectStore('drafts');
                const expired = IDBKeyRange.upperBound(Date.now() - 7 * 86400000);
                store.index('updated').openCursor(expired).onsuccess = event => {
                    const cursor = event.target.result;
                    if (cursor) { cursor.delete(); cursor.continue(); }
                };
                resolve(db);
            };
        });
    }
    const prefix = app.dataset.draftScope + '/';
    if (!box) {
        openDrafts().then(db => {
            db.transaction('drafts', 'readwrite').objectStore('drafts').delete(prefix + saved);
            db.close();
        }).catch(() => {});
        return;
    }
    const form = box.closest('form');
    const fields = form.elements;
    const draft = fields.draft_id.value;
    url.searchParams.set('brouillon', draft);
    history.replaceState(history.state, '', url);
    const key = prefix + draft;
    const controls = ['logo_layout', 'logo_side', 'logo_w', 'logo_x', 'logo_offset', 'logo_y'];
    const img = box.querySelector('img');
    const savedImage = img.getAttribute('src');
    const status = box.querySelector('[role=status]');
    const submit = form.querySelector('[type=submit], .button-primary');
    let db, file = null, fileUrl = '', bytes, revision = 0, touched = false;
    function refresh() {
        const hasImage = !!(file || savedImage);
        img.hidden = fields.remove_logo.checked || !hasImage;
        if (hasImage) img.src = fileUrl || savedImage;
        else img.removeAttribute('src');
        box.querySelector('#q-logo-remove').hidden = !hasImage;
        const inline = fields.logo_layout.value === 'inline';
        box.querySelector('#q-logo-side').hidden = !inline;
        box.querySelector('#q-logo-position').hidden = inline;
        for (const input of box.querySelectorAll('input[type=range]')) {
            input.parentElement.querySelector('output').value = input.value + ' ' + input.dataset.unit;
        }
    }
    function setFile(value, storedBytes) {
        if (fileUrl) URL.revokeObjectURL(fileUrl);
        file = value;
        bytes = storedBytes;
        fileUrl = file ? URL.createObjectURL(file) : '';
    }
    async function persist() {
        if (!db) return;
        const current = ++revision;
        status.textContent = 'Conservation du brouillon…';
        const failed = () => { if (current === revision) status.textContent = 'Enregistre le modèle pour conserver le logo.'; };
        try {
            // WebKit can store the bytes even when its private database rejects File objects.
            if (file) bytes ??= file.arrayBuffer();
            const buffer = await bytes;
            if (current !== revision) return;
            const settings = Object.fromEntries(controls.map(k => [k, fields[k].value]));
            const tx = db.transaction('drafts', 'readwrite');
            tx.objectStore('drafts').put({buffer, name:file?.name, type:file?.type, settings,
                remove:fields.remove_logo.checked, updated:Date.now()}, key);
            tx.oncomplete = () => { if (current === revision) status.textContent = 'Réglages du logo conservés dans cet onglet.'; };
            tx.onabort = failed;
        } catch { failed(); }
    }
    box.addEventListener('input', event => {
        touched = true;
        if (event.target === fields.logo) {
            const selected = fields.logo.files[0];
            if (!selected) return;
            if (selected.size > 3 * 1024 * 1024 || !['image/png', 'image/jpeg'].includes(selected.type)) {
                fields.logo.value = '';
                status.textContent = 'Choisis une image PNG ou JPEG de 3 Mo maximum.';
                return;
            }
            setFile(selected);
            fields.remove_logo.checked = false;
        }
        refresh();
        persist();
    });
    form.addEventListener('formdata', event => {
        if (fields.remove_logo.checked) event.formData.delete('logo');
        else if (file) event.formData.set('logo', file, file.name);
    });
    // The file picker can finish before the deferred admin script attaches its listener.
    if (fields.logo.files.length) fields.logo.dispatchEvent(new Event('input',{bubbles:true}));
    refresh();
    submit.disabled = true;
    openDrafts().then(database => {
        db = database;
        const read = db.transaction('drafts').objectStore('drafts').get(key);
        read.onsuccess = () => {
            const record = read.result;
            if (touched) { persist(); return; }
            if (!record) return;
            setFile(record.buffer ? new File([record.buffer],record.name,{type:record.type}) : null,record.buffer);
            for (const name of controls) fields[name].value = record.settings[name];
            fields.remove_logo.checked = record.remove;
            refresh();
            form.dispatchEvent(new Event('change'));
            status.textContent = 'Réglages du logo restaurés.';
        };
        read.transaction.oncomplete = read.transaction.onabort = () => { submit.disabled = false; };
    }).catch(() => {
        submit.disabled = false;
        status.textContent = 'Enregistre le modèle pour conserver le logo.';
    });
})();
