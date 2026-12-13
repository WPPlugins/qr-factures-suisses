(() => {
    'use strict';
    const entry = document.querySelector('#q-client-entry');
    if (!entry) return;
    const name = entry.querySelector('#q-client-name');
    const combo = entry.querySelector('.q-client-combo');
    const browse = entry.querySelector('#q-browse-clients');
    const popup = entry.querySelector('.q-client-popup');
    const list = entry.querySelector('[role=listbox]');
    const message = entry.querySelector('.q-search-message');
    const more = entry.querySelector('#q-more-clients');
    const save = entry.querySelector('#q-save-client');
    const status = entry.querySelector('#q-client-status');
    const fields = Array.from(entry.querySelectorAll('input[name^="client["]'));
    let controller, timer, query, page, active, selected;
    let results = [];
    if (name.value) {
        selected = Object.fromEntries(fields.map(field => [field.name.slice(7,-1),field.value]));
        selected.id = name.dataset.id;
        selected.fingerprint = name.dataset.previous;
    }
    function updateSaveLabel() {
        save.textContent = selected?.id ? 'Mettre à jour la fiche' : 'Enregistrer dans le carnet';
    }
    updateSaveLabel();

    async function request(params, signal) {
        const body = new URLSearchParams({action:'algoria_qr_clients', _ajax_nonce:entry.dataset.nonce, ...params});
        const response = await fetch(entry.dataset.endpoint, {method:'POST',credentials:'same-origin',body,signal});
        const json = await response.json().catch(() => null);
        if (!response.ok || !json?.success) {
            throw new Error(typeof json?.data === 'string' ? json.data : 'Carnet indisponible. Réessaie dans un instant.');
        }
        return json.data;
    }
    function close() {
        clearTimeout(timer);
        controller?.abort();
        popup.hidden = true;
        name.setAttribute('aria-expanded','false');
        browse.setAttribute('aria-expanded','false');
        name.removeAttribute('aria-activedescendant');
    }
    function choose(index) {
        selected = results[index];
        updateSaveLabel();
        for (const field of fields) field.value = selected[field.name.slice(7,-1)];
        status.textContent = '';
        entry.dispatchEvent(new Event('change',{bubbles:true}));
        close();
        name.focus();
    }
    async function load(next) {
        controller?.abort();
        controller = new AbortController();
        const signal = controller.signal;
        more.disabled = true;
        try {
            const data = await request({operation:'search',query,list_page:next},signal);
            if (signal.aborted) return;
            page = next;
            const firstNew = results.length;
            for (const client of data.clients) {
                const option = document.createElement('li');
                option.id = 'q-client-option-' + client.id;
                option.dataset.index = results.length;
                option.setAttribute('role','option');
                option.setAttribute('aria-selected','false');
                const title = document.createElement('strong');
                const detail = document.createElement('span');
                title.textContent = client.name;
                detail.textContent = [client.street,client.house].filter(Boolean).join(' ') +
                    ' · ' + client.country + '-' + client.zip + ' ' + client.city;
                option.append(title,detail);
                list.append(option);
                results.push(client);
            }
            message.textContent = results.length ? '' : (query ? 'Aucun client correspondant.' : 'Le carnet est vide.');
            more.hidden = !data.more;
            if (next > 1 && document.activeElement === more) {
                name.focus();
                highlight(firstNew);
            }
        } catch (error) {
            if (!signal.aborted) message.textContent = error.message;
        } finally {
            if (!signal.aborted) more.disabled = false;
        }
    }
    function search(value, delay) {
        clearTimeout(timer);
        controller?.abort();
        query = value.trim();
        page = 0;
        active = -1;
        results = [];
        list.replaceChildren();
        more.hidden = true;
        popup.hidden = false;
        name.setAttribute('aria-expanded','true');
        browse.setAttribute('aria-expanded','true');
        name.removeAttribute('aria-activedescendant');
        message.textContent = 'Recherche…';
        timer = setTimeout(() => load(1),delay);
    }
    function highlight(index) {
        if (!results.length) return;
        if (active >= 0) list.children[active].setAttribute('aria-selected','false');
        active = Math.max(0,Math.min(index,results.length-1));
        const option = list.children[active];
        option.setAttribute('aria-selected','true');
        name.setAttribute('aria-activedescendant',option.id);
        option.scrollIntoView({block:'nearest'});
    }
    browse.addEventListener('click', () => {
        if (!popup.hidden && query === '') { close(); return; }
        name.focus();
        search('',0);
    });
    name.addEventListener('input', () => {
        if (selected && name.value !== selected.name) {
            for (const field of fields) {
                const key = field.name.slice(7,-1);
                if (key !== 'name' && field.value === selected[key]) field.value = key === 'country' ? 'CH' : '';
            }
            selected = null;
            updateSaveLabel();
        }
        if (name.value.trim()) search(name.value,90);
        else close();
    });
    name.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape') { close(); return; }
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (popup.hidden) search(name.value,0);
            else highlight(active + (event.key === 'ArrowDown' ? 1 : -1));
        }
        if (event.key === 'Enter' && !popup.hidden) {
            event.preventDefault();
            if (active >= 0) choose(active);
            else close();
        }
    });
    list.addEventListener('mousedown', event => event.preventDefault());
    list.addEventListener('click', event => {
        const option = event.target.closest('[role=option]');
        if (option) choose(Number(option.dataset.index));
    });
    more.addEventListener('click', () => load(page+1));
    combo.addEventListener('focusout', event => {
        if (event.relatedTarget && !combo.contains(event.relatedTarget)) close();
    });
    document.addEventListener('pointerdown', event => {
        if (!popup.hidden && !combo.contains(event.target)) close();
    });
    entry.addEventListener('input', () => { status.textContent = ''; });
    save.addEventListener('click', async () => {
        close();
        if (!fields.every(field => field.reportValidity())) return;
        const address = Object.fromEntries(fields.map(field => [field.name,field.value]));
        save.disabled = true;
        status.textContent = 'Enregistrement…';
        try {
            const record = await request({operation:'save',client_id:selected?.id || '',previous:selected?.fingerprint || '', ...address});
            if (fields.every(field => field.value === address[field.name])) {
                selected = record;
                updateSaveLabel();
                status.textContent = 'Client enregistré dans le carnet.';
            }
        } catch (error) {
            status.textContent = error.message;
        } finally { save.disabled = false; }
    });
})();
