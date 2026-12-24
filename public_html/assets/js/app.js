document.documentElement.classList.add('bp-js');

document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('[data-bp-upgrade-status-url]');
    if (!form || !window.fetch || !window.crypto?.getRandomValues || !window.AbortController) return;

    const panel = document.querySelector('[data-bp-upgrade-status]');
    const workflow = panel?.querySelector('[data-bp-upgrade-workflow]');
    if (!workflow) return;
    const heading = panel.querySelector('h2');
    const message = panel.querySelector('[data-bp-upgrade-message]');
    const steps = [...workflow.querySelectorAll('[data-bp-upgrade-stage]')];
    const details = panel.querySelector('[data-bp-upgrade-details]');
    const refresh = panel.querySelector('[data-bp-upgrade-return]');
    const stages = {
        checking: 'Checking the signed stable release index…',
        downloading: 'Downloading the release package…',
        verifying: 'Verifying the release package…',
        backing_up: 'Creating a rollback backup…',
        installing: 'Installing the release…',
        health_check: 'Checking the updated installation…',
        rolling_back: 'Restoring the rollback backup…',
    };
    let active = false;
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (active) return;
        active = true;
        const run = Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
        const data = new FormData(form);
        data.set('progress_run', run);
        form.querySelector('button[type="submit"]').disabled = true;
        panel.dataset.state = 'running';
        panel.querySelector('[data-bp-upgrade-running-icon]').hidden = false;
        panel.querySelector('[data-bp-upgrade-complete-icon]').hidden = true;
        heading.textContent = 'Upgrade in progress';
        workflow.hidden = false;
        details.hidden = true;
        steps.forEach((step) => {
            step.classList.remove('is-complete');
            step.removeAttribute('aria-current');
        });
        panel.hidden = false;
        message.textContent = 'Starting the upgrade…';

        const statusUrl = new URL(form.dataset.bpUpgradeStatusUrl, window.location.href);
        statusUrl.searchParams.set('run', run);
        const polling = new AbortController();
        let timer, currentStage = '';
        const poll = async () => {
            try {
                const response = await fetch(statusUrl, {redirect: 'error', signal: polling.signal});
                if (response.ok) {
                    const {stage} = await response.json();
                    if (!polling.signal.aborted && Object.hasOwn(stages, stage) && stage !== currentStage) {
                        currentStage = stage;
                        const index = steps.findIndex((step) => step.dataset.bpUpgradeStage === stage);
                        steps.forEach((step, position) => {
                            step.classList.toggle('is-complete', position < index);
                            if (position === index) step.setAttribute('aria-current', 'step');
                            else step.removeAttribute('aria-current');
                        });
                        message.textContent = stages[stage];
                    }
                }
            } catch {
                // Status can be briefly unavailable as release files are replaced.
            } finally {
                if (!polling.signal.aborted) timer = setTimeout(poll, 800);
            }
        };
        try {
            const request = fetch(form.action, {method: 'POST', body: data, redirect: 'error'});
            timer = setTimeout(poll, 300);
            const response = await request;
            const result = await response.json();
            if (typeof result.message !== 'string') throw new Error();
            if (!response.ok || !result.ok) {
                panel.dataset.state = 'failed';
                heading.textContent = 'Upgrade failed';
                message.textContent = result.message;
                refresh.hidden = false;
            } else {
                const installed = result.outcome === 'installed';
                panel.dataset.state = 'complete';
                panel.querySelector('[data-bp-upgrade-running-icon]').hidden = true;
                panel.querySelector('[data-bp-upgrade-complete-icon]').hidden = false;
                heading.textContent = installed ? 'Upgrade complete' : 'Current version confirmed';
                message.textContent = result.summary ?? result.message;
                if (typeof result.version === 'string') {
                    document.getElementById('bp-installed-version').textContent = result.version;
                }
                document.getElementById('bp-stable-check-result')?.closest('.bp-admin-stat')?.remove();
                if (installed) {
                    details.querySelector('p').textContent = result.message;
                    details.hidden = false;
                    refresh.hidden = false;
                } else {
                    form.querySelector('button[type="submit"]').disabled = false;
                    active = false;
                }
            }
        } catch {
            panel.dataset.state = 'failed';
            heading.textContent = 'Upgrade result unavailable';
            message.textContent = 'Refresh Updates to check the installed version before trying again.';
            refresh.hidden = false;
        } finally {
            polling.abort();
            clearTimeout(timer);
            workflow.hidden = true;
        }
    });
});

document.addEventListener('DOMContentLoaded', () => {
    if (!window.fetch || !window.AbortController) return;
    document.querySelectorAll('[data-bp-date-formats]').forEach((panel) => {
        const form = panel.closest('form');
        const error = panel.querySelector('[data-bp-format-error]');
        let timer, generation = 0, pending;
        const update = () => {
            const current = ++generation;
            clearTimeout(timer);
            pending?.abort();
            timer = setTimeout(async () => {
                const data = new FormData();
                for (const name of ['csrf_token', 'timezone', 'date_format', 'time_format', 'date_format_custom', 'time_format_custom']) {
                    const input = form.querySelector('[name="' + name + '"]:checked') || form.querySelector('[name="' + name + '"]');
                    if (input) data.set(name, input.value);
                }
                pending = new AbortController();
                try {
                    const response = await fetch(panel.dataset.previewUrl, {method: 'POST', body: data, credentials: 'same-origin', redirect: 'error', signal: pending.signal});
                    const result = await response.json();
                    if (current !== generation) return;
                    if (!response.ok || !result.ok) throw new Error(result.message || 'Preview unavailable.');
                    for (const kind of ['date', 'time']) panel.querySelector('[data-bp-format-preview="' + kind + '"]').textContent = result[kind];
                    panel.querySelectorAll('.bp-format-choice input').forEach((input) => {
                        const example = result.examples?.[input.name.split('_')[0]]?.[input.value];
                        if (example !== undefined) input.nextElementSibling.textContent = example;
                    });
                    error.hidden = true;
                } catch (failure) {
                    if (current !== generation || failure.name === 'AbortError') return;
                    error.textContent = failure.message || 'Preview unavailable. Save Settings to refresh it.';
                    error.hidden = false;
                }
            }, 250);
        };
        panel.addEventListener('input', (event) => {
            if (event.target.name?.endsWith('_format_custom')) {
                const kind = event.target.name.split('_')[0];
                panel.querySelector('[name="' + kind + '_format"][value="custom"]').checked = true;
            }
            update();
        });
        form.querySelector('[name="timezone"]')?.addEventListener('change', update);
    });
});

function setEditorFocusMode(editor, button, active) {
    if (active) {
        const current = document.querySelector('.uif-editor.bp-editor-focus-mode');
        if (current && current !== editor) {
            current.querySelector('.bp-editor-focus-toggle')?.click();
        }
        editor.dataset.bpScrollY = String(window.scrollY);
    }

    editor.classList.toggle('bp-editor-focus-mode', active);
    document.body.classList.toggle('bp-editor-focus-open', active);
    button.setAttribute('aria-pressed', active ? 'true' : 'false');
    button.setAttribute('aria-label', active ? 'Exit focus mode' : 'Focus mode');
    button.setAttribute('title', active ? 'Exit focus mode' : 'Focus mode');
    button.querySelector('span').textContent = active ? 'Exit focus' : 'Focus';

    if (active) {
        const editable = editor.querySelector('[contenteditable="true"], .uif-editor-source');
        editable?.focus({ preventScroll: true });
        return;
    }

    const scrollY = Number(editor.dataset.bpScrollY || 0);
    window.scrollTo({ top: scrollY });
    button.focus({ preventScroll: true });
}

function activeEditorSurface(editor) {
    const source = editor.querySelector('.uif-editor-source');
    if (source instanceof HTMLTextAreaElement && !source.hidden) {
        return source;
    }
    return editor.querySelector('.uif-editor-surface[contenteditable="true"]');
}

// Read the active UIF surface before taking a form snapshot, including source mode.
function syncContentEditorFields(form) {
    form.querySelectorAll('[data-bp-content-editor]').forEach((host) => {
        const field = host.querySelector('textarea');
        const editor = host.querySelector('.uif-editor');
        const surface = editor && activeEditorSurface(editor);
        if (!field || !surface) return;
        field.value = surface instanceof HTMLTextAreaElement ? surface.value : surface.innerHTML;
    });
}

function newPostTaxonomyInput(select) {
    if (!select.selectedOptions[0]?.hasAttribute('data-bp-taxonomy-add')) return null;
    return select.closest('[data-bp-post-taxonomy]')?.querySelector('input') ?? null;
}

function enhancePostTaxonomy() {
    document.querySelectorAll('[data-bp-post-taxonomy]').forEach((group) => {
        const select = group.querySelector('select');
        const label = group.querySelector('[data-bp-post-taxonomy-new]');
        const input = label.querySelector('input');
        const refresh = () => {
            const creating = newPostTaxonomyInput(select) !== null;
            label.hidden = !creating;
            input.disabled = !creating;
            input.required = creating;
        };
        select.addEventListener('input', refresh);
        select.addEventListener('change', refresh);
        select.form.addEventListener('submit', (event) => {
            if (!event.defaultPrevented && !input.disabled && !input.reportValidity()) event.preventDefault();
        });
        refresh();
    });
}

function enhanceEditorRecovery() {
    document.querySelectorAll('form[data-bp-recovery]').forEach((form) => {
        const status = form.querySelector('[data-bp-recovery-status]');
        const retry = form.querySelector('[data-bp-recovery-retry]');
        if (!status || !window.crypto?.getRandomValues || !window.fetch) return;
        const enabled = form.dataset.bpRecoveryEnabled === 'true';
        const fields = new Set(JSON.parse(form.dataset.bpRecoveryFields));
        const branch = Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, '0')).join('');
        const snapshot = () => {
            syncContentEditorFields(form);
            const data = new FormData(form), values = {};
            if (form.querySelector('[data-bp-page-blocks]')) {
                fields.forEach((name) => { if (name.startsWith('block_')) values[name] = []; });
            }
            for (const [key, value] of data) {
                if (typeof value !== 'string') continue;
                const indexed = key.match(/^([a-z_]+)\[([0-9]*)\]$/);
                const name = indexed ? indexed[1] : key;
                if (!fields.has(name)) continue;
                if (!indexed) values[name] = value;
                else {
                    values[name] ??= indexed[2] === '' ? [] : {};
                    if (indexed[2] === '') values[name].push(value);
                    else values[name][indexed[2]] = value;
                }
            }
            for (const select of form.querySelectorAll('[data-bp-post-taxonomy] select')) {
                const input = newPostTaxonomyInput(select);
                if (input && fields.has(select.name)) values[select.name] = input.value;
            }
            // Full form changes also include publication and code fields, which are never autosaved.
            return {fields: values, full: JSON.stringify(Array.from(data, ([key, value]) => [key, typeof value === 'string' ? value : value.name]))};
        };
        const first = snapshot();
        let savedFields = JSON.stringify(first.fields), dirty = form.dataset.bpRecovered === 'true';
        let revision = '', busy = false, timer, failures = 0, submitting = false, submitPending = false;
        let finished = Promise.resolve(), settle;
        const initial = first.full;
        const schedule = (delay = 1800) => { clearTimeout(timer); timer = setTimeout(save, delay); };
        const save = async () => {
            if (busy || submitting || !enabled) return;
            const current = snapshot(), encoded = JSON.stringify(current.fields);
            if (encoded === savedFields && !(dirty && revision === '' && form.dataset.bpRecovered === 'true')) return;
            busy = true;
            finished = new Promise((resolve) => { settle = resolve; });
            retry.hidden = true;
            status.textContent = 'Saving private recovery…';
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), 20000);
            try {
                const response = await fetch(form.dataset.bpRecoveryUrl, {
                    method: 'POST', credentials: 'same-origin', redirect: 'error', signal: controller.signal,
                    headers: {'Content-Type': 'application/json', 'X-CSRF-Token': form.elements.namedItem('csrf_token')?.value || ''},
                    body: JSON.stringify({type: form.dataset.bpRecovery, identifier: form.dataset.bpRecoveryIdentifier,
                        branch, base_revision: form.elements.namedItem('expected_revision')?.value || '', recovery_revision: revision, fields: current.fields})
                });
                if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Sign-in may have expired. Keep this editor open and copy your text before signing in.');
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.error || 'Recovery is unavailable. Your editor values remain here.');
                revision = result.recovery.revision;
                savedFields = encoded;
                failures = 0;
                status.textContent = 'Private recovery saved. Use the save action to apply changes.';
            } catch (error) {
                failures += 1;
                status.textContent = error.name === 'AbortError' ? 'Recovery timed out. Your editor values remain here.' : error.message;
                retry.hidden = false;
            } finally {
                clearTimeout(timeout);
                busy = false;
                settle();
                if (!submitting && JSON.stringify(snapshot().fields) !== savedFields && failures < 4) schedule(Math.min(30000, 2000 * (2 ** failures)));
            }
        };
        const changed = () => {
            const current = snapshot();
            dirty = current.full !== initial || form.dataset.bpRecovered === 'true';
            if (JSON.stringify(current.fields) !== savedFields) {
                status.textContent = enabled ? 'Unsaved changes. Private recovery pending…' : 'Unsaved changes. Private recovery needs host encryption support.';
                schedule();
            } else if (dirty) status.textContent = 'Unsaved changes. Use the save action to apply changes.';
        };
        form.addEventListener('input', changed);
        form.addEventListener('change', changed);
        form.addEventListener('bp:content-change', changed);
        // Adding/removing/reordering blocks can change hidden fields without an input event.
        const blocks = form.querySelector('[data-bp-page-blocks]');
        if (blocks) new MutationObserver(changed).observe(blocks, {childList: true, subtree: true});
        retry.addEventListener('click', () => { failures = 0; save(); });
        form.addEventListener('submit', async (event) => {
            if (submitting || event.defaultPrevented) return;
            syncContentEditorFields(form);
            if (event.submitter?.hasAttribute('data-bp-page-preview')) return;
            if (!enabled) { submitting = true; return; }
            event.preventDefault();
            if (submitPending) return;
            submitPending = true;
            clearTimeout(timer);
            // Preserve the latest form before a validation/conflict response replaces the editor.
            await finished;
            await save();
            clearTimeout(timer);
            submitting = true;
            // A publishing-only change can finish recovery before the browser exits the original submit.
            const submitter = event.submitter instanceof HTMLElement ? event.submitter : undefined;
            window.setTimeout(() => form.requestSubmit(submitter), 0);
        });
        window.addEventListener('beforeunload', (event) => {
            if (!submitting && (dirty || snapshot().full !== initial)) { event.preventDefault(); event.returnValue = ''; }
        });
        if (!enabled) status.textContent = 'Private recovery needs host encryption support. Use the save action to retain changes.';
        else if (dirty) schedule();
    });
}

function openEditorMedia(host, link, event) {
    if (!host || !window.HTMLDialogElement || !window.fetch) return;
    event.preventDefault();
    const field = host.hasAttribute('data-bp-media-field') ? host.querySelector('input') : null;
    const editor = host.querySelector('.uif-editor');
    const sourceFrame = host.querySelector('[data-bp-source-preview]');
    const visualBody = sourceFrame && !sourceFrame.hidden && sourceFrame.contentDocument?.body.contentEditable === 'true' ? sourceFrame.contentDocument.body : null;
    const surface = field || (editor ? activeEditorSurface(editor) : visualBody || host.querySelector('textarea'));
    if (!surface) return;
    const cursor = surface instanceof HTMLTextAreaElement ? [surface.selectionStart, surface.selectionEnd] : null;
    const selection = surface.ownerDocument.getSelection();
    const range = !cursor && selection?.rangeCount && surface.contains(selection.getRangeAt(0).commonAncestorContainer) ? selection.getRangeAt(0).cloneRange() : null;
    const returnFocus = link;
    const dialog = document.createElement('dialog');
    dialog.className = 'bp-media-picker';
    const title = field ? 'Choose or upload an image' : 'Insert an image';
    dialog.setAttribute('aria-label', title);
    // This fixed markup contains no library metadata or user-provided HTML.
    dialog.innerHTML = '<header><h2>' + title + '</h2><button type="button" class="bp-button bp-button-secondary" data-picker-close>Cancel</button></header>' +
        '<form class="bp-filter-form" data-picker-search><label>Search images<input type="search" name="q" maxlength="160"></label><button class="bp-button bp-button-secondary">Search</button></form>' +
        '<p role="status" aria-live="polite" data-picker-status></p><div class="bp-media-picker-grid" data-picker-items></div>' +
        '<nav aria-label="Image results"><button type="button" class="bp-button bp-button-secondary" data-picker-prev>Previous</button><span data-picker-page></span><button type="button" class="bp-button bp-button-secondary" data-picker-next>Next</button></nav>' +
        '<form class="bp-form bp-compact-form" data-picker-insert hidden><strong data-picker-selected></strong><label>Alt text<input name="alt" maxlength="1000"><span class="bp-field-help">Describe the image’s purpose in this content.</span></label>' +
        '<label class="bp-check-option"><input type="checkbox" name="decorative">Decorative image (empty alt text)</label><label>Caption<textarea name="caption" rows="2" maxlength="2000"></textarea></label><button class="bp-button">Insert image</button></form>' +
        '<details><summary>Upload images</summary><form class="bp-form bp-compact-form" data-picker-upload><label>Image files<input type="file" name="media[]" accept="image/jpeg,image/png,image/webp,image/avif,image/gif" multiple required></label><label class="bp-check-option"><input type="checkbox" name="generate_variants" value="1" checked>Generate responsive copies when supported</label><span class="bp-field-help" data-picker-limit></span><button class="bp-button bp-button-secondary">Upload images</button></form></details>';
    document.body.append(dialog);
    const status = dialog.querySelector('[data-picker-status]');
    const items = dialog.querySelector('[data-picker-items]');
    const search = dialog.querySelector('[data-picker-search]');
    const insert = dialog.querySelector('[data-picker-insert]');
    const upload = dialog.querySelector('[data-picker-upload]');
    if (field) dialog.querySelector('header').after(upload.closest('details'));
    let page = 1, pages = 1, chosen, generation = 0, closed = false, inserted = false, pending;
    const readJson = async (response) => {
        if (!response.headers.get('Content-Type')?.includes('application/json')) throw new Error('Sign-in may have expired. Keep your editor open and sign in again.');
        const data = await response.json();
        if (!response.ok) throw new Error(data.error || 'The image library is unavailable.');
        return data;
    };
    const load = async (requested = 1) => {
        const current = ++generation;
        pending?.abort(); const controller = new AbortController(); pending = controller;
        const timeout = setTimeout(() => controller.abort(), 20000);
        status.textContent = 'Loading images…';
        try {
            const url = new URL(link.dataset.bpPickerUrl, location.href);
            url.searchParams.set('q', search.elements.q.value); url.searchParams.set('page', String(requested));
            const data = await readJson(await fetch(url, {credentials: 'same-origin', redirect: 'error', signal: controller.signal}));
            if (closed || current !== generation) return;
            page = data.page; pages = data.pages; chosen = null; insert.hidden = true; items.replaceChildren();
            for (const item of data.items) {
                const url = new URL(item.url, location.href);
                if (url.origin !== location.origin || !['https:', 'http:'].includes(url.protocol)) continue;
                const button = document.createElement('button'); button.type = 'button'; button.className = 'bp-media-picker-item';
                button.setAttribute('aria-pressed', 'false');
                const image = document.createElement('img'); image.src = url.href; image.alt = ''; image.loading = 'lazy'; image.decoding = 'async';
                const name = document.createElement('span'); name.textContent = item.name;
                const dimensions = document.createElement('small'); dimensions.textContent = item.width + ' × ' + item.height;
                button.append(image, name, dimensions);
                button.addEventListener('click', async () => {
                    if (field) {
                        // The picker returns a mounted URL. Collection values are portable site paths.
                        const base = host.dataset.bpMediaField;
                        const path = url.pathname.slice(base.length);
                        if (!url.pathname.startsWith(base) || !/^\/(assets|media)\//.test(path)) {
                            status.textContent = 'Choose an image from this site’s Media library.';
                            return;
                        }
                        field.value = path;
                        field.dispatchEvent(new Event('input', {bubbles: true}));
                        field.dispatchEvent(new Event('change', {bubbles: true}));
                        inserted = true; dialog.close();
                        return;
                    }
                    chosen = {...item, url: url.pathname};
                    items.querySelectorAll('button').forEach((row) => row.setAttribute('aria-pressed', String(row === button)));
                    insert.hidden = false;
                    insert.querySelector('[data-picker-selected]').textContent = item.name;
                    insert.elements.alt.value = item.metadata.alt; insert.elements.alt.disabled = false;
                    insert.elements.decorative.checked = false; insert.elements.caption.value = item.metadata.caption;
                    insert.elements.alt.focus();
                    // Strong byte/variant inspection is limited to the selected image, not the collection.
                    try {
                        const detail = new URL(link.dataset.bpPickerUrl, location.href); detail.searchParams.set('id', item.id);
                        const data = await readJson(await fetch(detail, {credentials: 'same-origin', redirect: 'error'}));
                        if (!closed && chosen?.id === item.id) chosen.srcset = data.items[0]?.srcset || '';
                    } catch (_) { /* The original remains usable when optional responsive copies are unavailable. */ }
                });
                items.append(button);
            }
            dialog.querySelector('[data-picker-page]').textContent = 'Page ' + page + ' of ' + pages;
            dialog.querySelector('[data-picker-prev]').disabled = page <= 1;
            dialog.querySelector('[data-picker-next]').disabled = page >= pages;
            dialog.querySelector('[data-picker-limit]').textContent = 'Up to 20 files; ' + Math.floor(data.max_upload_bytes / 1048576) + ' MB each. Host upload rules also apply.';
            status.textContent = !items.childElementCount ? 'No matching images. Upload an image or change the search.'
                : field ? 'Select an image to use it in this field.' : 'Choose an image, then review its alt text and caption.';
        } catch (error) { if (!closed && current === generation) status.textContent = error.name === 'AbortError' ? 'Image search timed out. Try again.' : error.message; }
        finally { clearTimeout(timeout); }
    };
    search.addEventListener('submit', (event) => { event.preventDefault(); load(); });
    dialog.querySelector('[data-picker-prev]').addEventListener('click', () => load(page - 1));
    dialog.querySelector('[data-picker-next]').addEventListener('click', () => load(page + 1));
    dialog.querySelector('[data-picker-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => { closed = true; pending?.abort(); dialog.remove(); (inserted ? surface : returnFocus)?.focus({preventScroll: true}); });
    insert.elements.decorative.addEventListener('change', () => { insert.elements.alt.disabled = insert.elements.decorative.checked; });
    insert.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!chosen) return;
        const decorative = insert.elements.decorative.checked, alt = insert.elements.alt.value.trim();
        if (!decorative && !alt) { status.textContent = 'Add alt text or mark this image decorative.'; insert.elements.alt.focus(); return; }
        if (link.hasAttribute('data-bp-gallery-media')) {
            const lines = surface.value.split('\n').filter((line) => line.trim());
            if (lines.length >= 24) { status.textContent = 'A gallery supports at most 24 images.'; return; }
            lines.push(chosen.url + ' | ' + (decorative ? '' : alt.replace(/[\r\n|]/g, ' ')));
            surface.value = lines.join('\n'); surface.dispatchEvent(new Event('input', {bubbles:true}));
            inserted = true; dialog.close(); return;
        }
        const image = document.createElement('img'); image.src = chosen.url; image.alt = decorative ? '' : alt;
        image.width = chosen.width; image.height = chosen.height; image.loading = 'lazy'; image.decoding = 'async';
        if (chosen.srcset && chosen.srcset.split(', ').every((entry) => {
            const parts = entry.match(/^(\S+) ([0-9]+)w$/);
            return parts && new URL(parts[1], location.href).origin === location.origin;
        })) { image.srcset = chosen.srcset; image.sizes = '100vw'; }
        let node = image;
        const caption = insert.elements.caption.value.trim();
        if (caption) { node = document.createElement('figure'); const text = document.createElement('figcaption'); text.textContent = caption; node.append(image, text); }
        if (cursor) surface.setRangeText(node.outerHTML, cursor[0], cursor[1], 'end');
        else if (range && surface.contains(range.commonAncestorContainer)) { range.deleteContents(); range.insertNode(node); range.setStartAfter(node); range.collapse(true); selection.removeAllRanges(); selection.addRange(range); }
        else surface.append(node);
        surface.dispatchEvent(new Event('input', {bubbles: true}));
        syncContentEditorFields(host.closest('form') || host);
        host.dispatchEvent(new Event('bp:content-change', {bubbles: true}));
        inserted = true; dialog.close();
    });
    upload.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!upload.reportValidity()) return;
        const files = upload.elements.namedItem('media[]').files;
        if (files.length > 20) { status.textContent = 'Choose at most 20 files.'; return; }
        const data = new FormData(upload);
        data.set('csrf_token', host.closest('form')?.elements.namedItem('csrf_token')?.value || '');
        const button = upload.querySelector('button'); button.disabled = true; status.textContent = 'Uploading images…';
        try {
            await readJson(await fetch(link.dataset.bpUploadUrl, {method: 'POST', body: data, credentials: 'same-origin', redirect: 'error', headers: {'Accept': 'application/json'}}));
            if (!closed) { upload.reset(); search.reset(); await load(); }
        } catch (error) { if (!closed) status.textContent = error.message; }
        finally { button.disabled = false; }
    });
    dialog.showModal(); load();
}

function enhanceEditorMedia() {
    document.querySelectorAll('form.bp-form [data-bp-media-field]').forEach((host) => {
        const field = host.querySelector('input');
        const image = host.querySelector('img');
        const preview = () => {
            image.hidden = true;
            const path = field.value.trim();
            if (!/^\/(assets|media)\/[\w/%~.-]+\.(jpe?g|png|gif|webp|avif)$/i.test(path)
                || /\/(?:\.|%2e){1,2}\/|%2f|%5c/i.test(path)) {
                image.removeAttribute('src');
                return;
            }
            image.src = host.dataset.bpMediaField + path;
        };
        image.addEventListener('load', () => { image.hidden = false; });
        field.addEventListener('input', preview);
        preview();
    });
    document.addEventListener('click', (event) => {
        const link = event.target.closest('[data-bp-editor-media]');
        if (link) openEditorMedia(link.closest('[data-bp-content-editor], [data-bp-media-field]'), link, event);
        const helper = event.target.closest('[data-bp-editor-insert]');
        const host = helper?.closest('[data-bp-content-editor]');
        if (host && !host.querySelector('.uif-editor')) insertEditorSnippet(host, helper.dataset.bpEditorInsert);
    });
}

function insertEditorSnippet(host, kind) {
    const editor = host.querySelector('.uif-editor');
    const frame = host.querySelector('[data-bp-source-preview]');
    const visualBody = frame && !frame.hidden && frame.contentDocument?.body.contentEditable === 'true' ? frame.contentDocument.body : null;
    const surface = editor ? activeEditorSurface(editor) : visualBody || host.querySelector('textarea');
    if (!surface) {
        return;
    }

    const snippets = {
        'inline-math': { content: '\\( E = mc^2 \\)', selected: 'E = mc^2', html: false },
        'display-math': { content: '\\[\nE = mc^2\n\\]', selected: 'E = mc^2', html: false },
        'code-block': { content: '<pre><code class="language-text">your_code_here()</code></pre>', selected: 'your_code_here()', html: true },
    };
    const snippet = snippets[kind];
    if (!snippet) {
        return;
    }

    if (surface instanceof HTMLTextAreaElement) {
        const start = surface.selectionStart ?? surface.value.length;
        const end = surface.selectionEnd ?? start;
        const prefix = start > 0 && surface.value[start - 1] !== '\n' ? '\n' : '';
        const suffix = end < surface.value.length && surface.value[end] !== '\n' ? '\n' : '';
        const inserted = prefix + snippet.content + suffix;
        surface.setRangeText(inserted, start, end, 'end');
        const selectedOffset = inserted.indexOf(snippet.selected);
        if (selectedOffset >= 0) {
            surface.setSelectionRange(start + selectedOffset, start + selectedOffset + snippet.selected.length);
        }
        surface.dispatchEvent(new Event('input', { bubbles: true }));
        surface.focus();
        return;
    }

    const selection = surface.ownerDocument.getSelection();
    let range = selection?.rangeCount ? selection.getRangeAt(0) : null;
    if (!range || !surface.contains(range.commonAncestorContainer)) {
        range = surface.ownerDocument.createRange();
        range.selectNodeContents(surface);
        range.collapse(false);
    }
    range.deleteContents();

    let selectedNode;
    if (snippet.html) {
        const pre = document.createElement('pre');
        const code = document.createElement('code');
        code.className = 'language-text';
        code.textContent = snippet.selected;
        pre.append(code);
        range.insertNode(pre);
        selectedNode = code.firstChild;
    } else {
        const text = document.createTextNode(snippet.content);
        range.insertNode(text);
        selectedNode = text;
    }
    surface.dispatchEvent(new Event('input', { bubbles: true }));
    if (selection && selectedNode) {
        const selectedOffset = selectedNode.textContent?.indexOf(snippet.selected) ?? -1;
        if (selectedOffset >= 0) {
            const selectedRange = surface.ownerDocument.createRange();
            selectedRange.setStart(selectedNode, selectedOffset);
            selectedRange.setEnd(selectedNode, selectedOffset + snippet.selected.length);
            selection.removeAllRanges();
            selection.addRange(selectedRange);
        }
    }
    surface.focus();
}

function enhanceMenuLibrary(library) {
    const filter = library.querySelector('[data-bp-library-filter]');
    const status = library.querySelector('[data-bp-library-status]');
    const entries = [...library.querySelectorAll('.bp-menu-library li')].reverse();
    const apply = () => {
        const query = filter.value.trim().toLowerCase();
        let matches = 0;
        for (const entry of entries) {
            const { label, url } = entry.firstElementChild.dataset;
            const matchesQuery = `${label} ${url}`.toLowerCase().includes(query);
            if (matchesQuery) matches++;
            entry.hidden = !matchesQuery && !entry.querySelector(':scope > ul > li:not([hidden])');
        }
        status.textContent = query === '' ? '' : matches === 0
            ? 'No published content matches.'
            : `${matches} matching ${matches === 1 ? 'destination' : 'destinations'}`;
    };
    filter.addEventListener('input', apply);
    filter.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
    });
    library.querySelector('[data-bp-library-tools]').hidden = false;
    apply();
}

function enhanceMenuBuilder() {
    document.querySelectorAll('[data-bp-menu-builder]').forEach((builder) => {
        const list = builder.querySelector('[data-bp-menu-list]');
        const template = builder.querySelector('[data-bp-menu-template]');
        const preview = builder.querySelector('[data-bp-menu-preview]');
        const empty = builder.querySelector('[data-bp-menu-empty]');
        const library = builder.querySelector('[data-bp-menu-library]');
        if (library) enhanceMenuLibrary(library);
        if (!(list instanceof HTMLElement) || !(template instanceof HTMLTemplateElement)) {
            return;
        }

        const rows = () => Array.from(list.querySelectorAll('[data-bp-menu-item]'));
        const rowId = (row) => row.getAttribute('data-item-id') || '';
        const rowLabel = (row) => row.querySelector('[data-bp-menu-label]')?.value.trim() || 'Untitled item';
        const rowType = (row) => row.querySelector('[data-bp-menu-type]')?.value || 'link';
        const rowParent = (row) => row.querySelector('[data-bp-menu-parent]')?.value || '';

        const makeId = () => {
            const random = window.crypto?.randomUUID?.().replaceAll('-', '').slice(0, 16)
                || `${Date.now().toString(16)}${Math.random().toString(16).slice(2, 10)}`;
            return `mi_${random}`;
        };

        const updateParentOptions = () => {
            const currentRows = rows();
            currentRows.forEach((row) => {
                const select = row.querySelector('[data-bp-menu-parent]');
                if (!(select instanceof HTMLSelectElement)) return;
                const selected = select.value;
                const id = rowId(row);
                select.replaceChildren(new Option('Top level', ''));
                currentRows.forEach((candidate) => {
                    if (candidate === row || rowType(candidate) === 'separator') return;
                    select.add(new Option(rowLabel(candidate), rowId(candidate)));
                });
                if (selected !== id && Array.from(select.options).some((option) => option.value === selected)) {
                    select.value = selected;
                }
            });
        };

        const depthFor = (row, currentRows) => {
            const byId = new Map(currentRows.map((candidate) => [rowId(candidate), candidate]));
            const seen = new Set([rowId(row)]);
            let parent = rowParent(row);
            let depth = 0;
            while (parent && byId.has(parent) && !seen.has(parent) && depth < 3) {
                seen.add(parent);
                depth += 1;
                parent = rowParent(byId.get(parent));
            }
            return depth;
        };

        const updateRow = (row, currentRows) => {
            const label = rowLabel(row);
            const type = rowType(row);
            const url = row.querySelector('[data-bp-menu-url]');
            row.querySelector('[data-bp-menu-summary-label]').textContent = label || 'New menu item';
            row.querySelector('[data-bp-menu-summary-type]').textContent = type.charAt(0).toUpperCase() + type.slice(1);
            row.querySelector('[data-bp-menu-summary-url]').textContent = url?.value.trim() || '';
            row.style.setProperty('--bp-menu-depth', String(depthFor(row, currentRows)));

            const hasDestination = !['heading', 'separator'].includes(type);
            if (url instanceof HTMLInputElement) {
                url.disabled = !hasDestination;
                url.required = hasDestination;
            }
            const labelInput = row.querySelector('[data-bp-menu-label]');
            if (labelInput instanceof HTMLInputElement) {
                labelInput.required = type !== 'separator';
            }
            row.classList.toggle('is-disabled', !(row.querySelector('[data-bp-menu-enabled]')?.checked ?? true));
        };

        const buildPreview = () => {
            if (!(preview instanceof HTMLElement)) return;
            const currentRows = rows();
            const children = new Map();
            currentRows.forEach((row) => {
                const parent = rowParent(row);
                if (!children.has(parent)) children.set(parent, []);
                children.get(parent).push(row);
            });

            const renderLevel = (parent, trail = new Set()) => {
                const levelRows = children.get(parent) || [];
                if (!levelRows.length) return null;
                const listNode = document.createElement('ol');
                levelRows.forEach((row) => {
                    const id = rowId(row);
                    if (trail.has(id)) return;
                    const item = document.createElement('li');
                    if (!(row.querySelector('[data-bp-menu-enabled]')?.checked ?? true)) item.classList.add('is-disabled');
                    const summary = document.createElement('span');
                    const strong = document.createElement('strong');
                    strong.textContent = rowLabel(row);
                    const small = document.createElement('small');
                    const presentation = row.querySelector('[data-bp-menu-presentation]')?.value || 'link';
                    const column = row.querySelector('[data-bp-menu-column]')?.value || '1';
                    small.textContent = `${rowType(row)}${presentation !== 'link' ? ` · ${presentation}` : ''}${presentation === 'mega' ? ` · column ${column}` : ''}`;
                    summary.append(strong, small);
                    item.append(summary);
                    const nextTrail = new Set(trail);
                    nextTrail.add(id);
                    const childList = renderLevel(id, nextTrail);
                    if (childList) item.append(childList);
                    listNode.append(item);
                });
                return listNode;
            };

            preview.replaceChildren(renderLevel('') || Object.assign(document.createElement('p'), { textContent: 'No menu items configured.' }));
        };

        const refresh = () => {
            updateParentOptions();
            const currentRows = rows();
            currentRows.forEach((row) => updateRow(row, currentRows));
            empty?.classList.toggle('is-visible', currentRows.length === 0);
            buildPreview();
        };

        const findLibraryParent = (values, currentRows) => {
            if (!values.parentUrl) return null;
            const eligible = currentRows.filter(candidate => rowType(candidate) !== 'separator'
                && candidate.querySelector('[data-bp-menu-enabled]')?.checked && depthFor(candidate, currentRows) < 3);
            const matchingUrl = eligible.filter(candidate => candidate.querySelector('[data-bp-menu-url]').value.trim() === values.parentUrl);
            if (matchingUrl.length === 1) return matchingUrl[0];
            if (matchingUrl.length > 0 || !values.parentLabel) return null;
            const headings = eligible.filter(candidate => rowType(candidate) === 'heading'
                && rowLabel(candidate).toLowerCase() === values.parentLabel.toLowerCase());
            return headings.length === 1 ? headings[0] : null;
        };

        const addItem = (values = {}) => {
            const currentRows = rows();
            if (currentRows.length >= 100) return;
            const id = makeId();
            const fragment = template.content.cloneNode(true);
            fragment.querySelectorAll('[name], [data-item-id]').forEach((element) => {
                if (element.hasAttribute('name')) element.setAttribute('name', element.getAttribute('name').replaceAll('__ID__', id));
                if (element.hasAttribute('data-item-id')) element.setAttribute('data-item-id', id);
            });
            fragment.querySelector('input[name="item_order[]"]')?.setAttribute('value', id);
            const idInput = fragment.querySelector(`input[name="menu_items[${id}][id]"]`);
            if (idInput) idInput.value = id;
            const row = fragment.querySelector('[data-bp-menu-item]');
            if (!row) return;
            row.querySelector('[data-bp-menu-label]').value = values.label || '';
            row.querySelector('[data-bp-menu-url]').value = values.url || '';
            row.querySelector('[data-bp-menu-type]').value = values.type || 'link';
            const parent = findLibraryParent(values, currentRows);
            list.append(fragment);
            refresh();
            if (parent) {
                row.querySelector('[data-bp-menu-parent]').value = rowId(parent);
                refresh();
            }
            row.querySelector('[data-bp-menu-label]')?.focus();
        };

        builder.addEventListener('click', (event) => {
            const add = event.target.closest('[data-bp-add-menu-item]');
            if (add) {
                addItem();
                return;
            }
            const library = event.target.closest('[data-bp-add-menu-library]');
            if (library) {
                addItem({
                    label: library.getAttribute('data-label') || '',
                    url: library.getAttribute('data-url') || '',
                    type: library.getAttribute('data-type') || 'link',
                    parentUrl: library.dataset.parentUrl,
                    parentLabel: library.dataset.parentLabel,
                });
                return;
            }
            const action = event.target.closest('[data-bp-menu-action], [data-bp-move]');
            const row = action?.closest('[data-bp-menu-item]');
            if (!action || !row) return;
            const kind = action.getAttribute('data-bp-menu-action') || action.getAttribute('data-bp-move');
            if (kind === 'remove') {
                if (window.confirm(`Remove “${rowLabel(row)}” from this menu?`)) {
                    const removedId = rowId(row);
                    rows().forEach((candidate) => {
                        const parent = candidate.querySelector('[data-bp-menu-parent]');
                        if (parent?.value === removedId) parent.value = rowParent(row);
                    });
                    row.remove();
                }
            } else if (kind === 'indent') {
                const previous = row.previousElementSibling;
                if (previous?.matches('[data-bp-menu-item]')) row.querySelector('[data-bp-menu-parent]').value = rowId(previous);
            } else if (kind === 'outdent') {
                const parentId = rowParent(row);
                const parent = rows().find((candidate) => rowId(candidate) === parentId);
                row.querySelector('[data-bp-menu-parent]').value = parent ? rowParent(parent) : '';
            } else {
                const sibling = kind === 'up' ? row.previousElementSibling : row.nextElementSibling;
                if (sibling) {
                    if (kind === 'up') list.insertBefore(row, sibling);
                    else list.insertBefore(sibling, row);
                }
            }
            refresh();
            action.focus();
        });

        builder.addEventListener('input', refresh);
        builder.addEventListener('change', refresh);

        let dragged = null;
        list.addEventListener('dragstart', (event) => {
            const row = event.target.closest('[data-bp-menu-item]');
            if (!row) return;
            dragged = row;
            row.classList.add('is-dragging');
            event.dataTransfer.effectAllowed = 'move';
        });
        list.addEventListener('dragover', (event) => {
            if (!dragged) return;
            event.preventDefault();
            const target = event.target.closest('[data-bp-menu-item]');
            if (!target || target === dragged) return;
            const box = target.getBoundingClientRect();
            list.insertBefore(dragged, event.clientY < box.top + box.height / 2 ? target : target.nextElementSibling);
        });
        list.addEventListener('dragend', () => {
            dragged?.classList.remove('is-dragging');
            dragged = null;
            refresh();
        });

        refresh();
    });
}

// Source remains canonical until a deliberate visual edit; switching views is read-only.
function enhanceSourceEditors(scope = document) {
    scope.querySelectorAll('[data-bp-source-editor]').forEach((host) => {
        if (host.dataset.bpSourceReady) return;
        host.dataset.bpSourceReady = 'true';
        const source = host.querySelector('textarea'), frame = host.querySelector('[data-bp-source-preview]');
        let view = 'source', timer;
        const paint = () => {
            frame.srcdoc = '<!doctype html><html><head><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src https: http: data:; style-src \'self\' \'unsafe-inline\'; font-src \'self\'; form-action \'none\'; base-uri \'none\'">' + (frame.dataset.bpPreviewHead || '') + '<style>body{font:16px/1.6 system-ui,sans-serif;padding:1rem;overflow-wrap:anywhere}img{max-width:100%;height:auto}body:focus{outline:none}</style></head><body>' + source.value + '</body></html>';
        };
        frame.addEventListener('load', () => {
            const body = frame.contentDocument?.body;
            if (!body) return;
            body.contentEditable = String(view === 'visual');
            frame.contentDocument.addEventListener('click', (event) => { if (event.target.closest('a')) event.preventDefault(); });
            body.addEventListener('input', () => {
                if (view !== 'visual') return;
                source.value = body.innerHTML;
                source.dispatchEvent(new Event('input', {bubbles:true}));
            });
        });
        host.querySelectorAll('[data-bp-source-view]').forEach((button) => button.addEventListener('click', () => {
            view = button.dataset.bpSourceView;
            host.querySelectorAll('[data-bp-source-view]').forEach((item) => item.setAttribute('aria-pressed', String(item === button)));
            host.dataset.bpEditorView = view;
            host.querySelector('.bp-editor-source-pane').hidden = view === 'visual';
            source.hidden = view === 'visual'; frame.hidden = view === 'source';
            host.querySelector('[data-bp-visual-toolbar]').hidden = view !== 'visual';
            paint();
        }));
        host.querySelectorAll('[data-bp-format]').forEach((button) => {
            button.addEventListener('mousedown', (event) => event.preventDefault());
            button.addEventListener('click', () => {
                if (view !== 'visual') return;
                const command = button.dataset.bpFormat;
                const value = command === 'createLink' ? window.prompt('Link URL') : command === 'formatBlock' ? 'h2' : null;
                if (command === 'createLink' && !value) return;
                frame.contentDocument.execCommand(command, false, value);
                source.value = frame.contentDocument.body.innerHTML; source.dispatchEvent(new Event('input', {bubbles:true}));
            });
        });
        source.addEventListener('input', () => {
            if (view !== 'preview') return;
            clearTimeout(timer); timer = setTimeout(paint, 150);
        });
        if (host.dataset.bpSourceInitial === 'visual') host.querySelector('[data-bp-source-view="visual"]').click();
    });
}

function enhanceGalleryLists(scope = document) {
    scope.querySelectorAll('[data-bp-gallery-images]').forEach((source) => {
        if (source.dataset.bpGalleryReady) return;
        source.dataset.bpGalleryReady = 'true';
        const host = source.closest('[data-bp-content-editor]'), list = host.querySelector('[data-bp-gallery-list]');
        const refresh = () => {
            list.replaceChildren();
            const lines = source.value.split('\n').filter((line) => line.trim());
            lines.forEach((line, index) => {
                const row = document.createElement('div'), text = document.createElement('span');
                text.textContent = `${index + 1}. ${line}`; row.append(text);
                [['↑', -1], ['↓', 1], ['Remove', 0]].forEach(([label, direction]) => {
                    const button = document.createElement('button'); button.type = 'button'; button.textContent = label;
                    button.setAttribute('aria-label', `${label} gallery image ${index + 1}`);
                    button.disabled = direction === -1 && index === 0 || direction === 1 && index === lines.length - 1;
                    button.addEventListener('click', () => {
                        if (direction === 0) lines.splice(index, 1);
                        else [lines[index], lines[index + direction]] = [lines[index + direction], lines[index]];
                        source.value = lines.join('\n'); source.dispatchEvent(new Event('input', {bubbles:true}));
                    }); row.append(button);
                }); list.append(row);
            });
        };
        source.addEventListener('input', refresh); refresh();
    });
}

function refreshBlockFields(row) {
    const type = row.querySelector('[data-bp-block-type]')?.value || 'html';
    row.querySelectorAll(':scope > [data-bp-block-field]').forEach((field) => { field.hidden = !field.dataset.bpBlockField.split(' ').includes(type); });
    row.querySelectorAll('[data-bp-block-category] option[data-bp-category-type]').forEach((option) => {
        option.hidden = option.dataset.bpCategoryType !== type && !option.selected;
        option.disabled = option.dataset.bpCategoryType !== type && !option.selected;
    });
    const container = row.querySelector(':scope > label input[name="block_container_rows[]"], :scope > label input[data-bp-cell-key="container"]');
    const options = row.querySelector(':scope > [data-bp-container-options]');
    if (options) options.hidden = !container?.checked;
    if (type === 'collection') refreshCollectionBlock(row);
}

function refreshCollectionBlock(row, reset = false) {
    const panel = row.querySelector(':scope > [data-bp-collection-options]');
    const builder = row.closest('[data-bp-collection-fields]');
    if (!panel || !builder) return;
    const id = panel.querySelector('[data-bp-collection]').value;
    const collections = JSON.parse(builder.dataset.bpCollectionFields || '{}');
    const fields = Object.hasOwn(collections, id) ? Object.entries(collections[id]) : [];
    for (const [selector, label] of [['[data-bp-collection-filter]', 'All records'], ['[data-bp-collection-sort]', 'Entry order'], ['[data-bp-collection-facet]', 'No visitor filter']]) {
        const field = panel.querySelector(selector);
        const selected = reset ? '' : field.value;
        field.replaceChildren(new Option(label, ''), ...fields.map(([key, name]) => new Option(name, key)));
        if (selected && !fields.some(([key]) => key === selected)) field.add(new Option(selected + ' (saved)', selected));
        field.value = selected;
    }
    const filter = panel.querySelector('[data-bp-collection-value]');
    if (reset) {
        filter.value = '';
        panel.querySelector('[data-bp-collection-selected-fields]').value = '';
    }
    renderCollectionFieldPicker(panel, fields);
}

function renderCollectionFieldPicker(panel, fields) {
    const picker = panel.querySelector('[data-bp-collection-field-picker]');
    const source = panel.querySelector('[data-bp-collection-selected-fields]');
    const names = new Map(fields);
    const selected = source.value.split(',').map((key) => key.trim()).filter(Boolean);
    if (fields.length === 0 && selected.length === 0) {
        source.closest('label').hidden = false;
        picker.hidden = true;
        return;
    }
    source.closest('label').hidden = true;
    picker.hidden = false;
    const label = document.createElement('label');
    const add = document.createElement('select');
    add.add(new Option('Choose a field', ''));
    for (const [key, name] of fields) if (!selected.includes(key)) add.add(new Option(name, key));
    add.disabled = add.options.length === 1;
    label.append('Add display field', add);
    const save = (focusIndex = -1, action = '') => {
        source.value = selected.join(',');
        source.dispatchEvent(new Event('input', {bubbles: true}));
        renderCollectionFieldPicker(panel, fields);
        const row = picker.querySelectorAll('li')[focusIndex];
        const button = row?.querySelector(`[data-action="${action}"]:not(:disabled)`);
        (button || row?.querySelector('button:not(:disabled)') || picker.querySelector('select:not(:disabled)'))?.focus();
    };
    add.addEventListener('change', () => { if (add.value) { selected.push(add.value); save(selected.length - 1, 'remove'); } });
    const title = document.createElement('strong');
    title.textContent = 'Display fields';
    picker.replaceChildren(title);
    if (selected.length === 0) {
        const help = document.createElement('p');
        help.className = 'bp-field-help';
        help.textContent = 'Showing all public fields. Add fields to choose what appears and in what order.';
        picker.append(help);
    } else {
        const list = document.createElement('ol');
        selected.forEach((key, index) => {
            const row = document.createElement('li');
            const name = names.get(key) || key + ' (saved)';
            row.append(name + ' ');
            for (const [action, text, target] of [['up', 'Move up', index - 1], ['down', 'Move down', index + 1], ['remove', 'Remove', index]]) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'bp-button bp-button-secondary';
                button.dataset.action = action;
                button.textContent = text;
                button.setAttribute('aria-label', text + ' ' + name);
                button.disabled = target < 0 || target >= selected.length;
                button.addEventListener('click', () => {
                    if (action === 'remove') selected.splice(index, 1);
                    else [selected[index], selected[target]] = [selected[target], selected[index]];
                    save(Math.min(target, selected.length - 1), action);
                });
                row.append(button, ' ');
            }
            list.append(row);
        });
        picker.append(list);
    }
    picker.append(label);
}

function enhancePublicCollections() {
    document.querySelectorAll('[data-bp-public-collection]').forEach((section) => {
        const controls = section.querySelector('[data-bp-collection-controls]');
        const search = section.querySelector('[data-bp-public-collection-search]');
        const facet = section.querySelector('[data-bp-public-collection-facet]');
        const status = section.querySelector('[data-bp-public-collection-status]');
        const navigation = section.querySelector('[data-bp-public-collection-pages]');
        const previous = section.querySelector('[data-bp-public-collection-previous]');
        const next = section.querySelector('[data-bp-public-collection-next]');
        const rows = Array.from(section.querySelectorAll('[data-bp-collection-item]'));
        const labels = rows.map((row) => row.textContent.trim().toLocaleLowerCase());
        const size = Number(section.dataset.bpPublicCollection) || rows.length;
        let page = 0;
        const render = () => {
            const query = search?.value.trim().toLocaleLowerCase() || '';
            let count = 0;
            rows.forEach((row, index) => {
                const matches = labels[index].includes(query) && (!facet?.value || row.dataset.bpCollectionCategory === facet.value);
                const position = matches ? count++ : -1;
                row.hidden = position < page * size || position >= (page + 1) * size;
            });
            const first = page * size + 1;
            const last = Math.min((page + 1) * size, count);
            const range = first === last ? String(first) : `${first}–${last}`;
            status.textContent = count === 0 ? 'No matching records.' : `Showing ${range} of ${count} ${count === 1 ? 'record' : 'records'}`;
            if (navigation) {
                navigation.hidden = count <= size;
                previous.disabled = page === 0;
                next.disabled = (page + 1) * size >= count;
            }
        };
        const reset = () => { page = 0; render(); };
        search?.addEventListener('input', reset);
        facet?.addEventListener('change', reset);
        previous?.addEventListener('click', () => { page--; render(); });
        next?.addEventListener('click', () => { page++; render(); });
        controls.hidden = false;
        render();
    });
}

function enhanceCollectionSchema() {
    document.querySelectorAll('[data-bp-collection-schema]').forEach((form) => {
        const fields = form.querySelector('[data-bp-collection-schema-fields]');
        const template = form.querySelector('[data-bp-collection-schema-template]');
        const add = form.querySelector('[data-bp-collection-add-field]');
        const status = form.querySelector('[data-bp-collection-order-status]');
        const maxFields = Number(form.dataset.bpCollectionSchema);
        let index = fields.children.length;
        const refresh = (type) => { type.closest('fieldset').querySelector('[data-bp-collection-choices]').hidden = type.value !== 'choice'; };
        const updateOrderButtons = () => {
            for (const row of fields.children) {
                for (const button of row.querySelectorAll('[data-bp-collection-move]')) {
                    button.hidden = false;
                    button.disabled = !(button.dataset.bpCollectionMove === 'up' ? row.previousElementSibling : row.nextElementSibling);
                }
            }
        };
        fields.querySelectorAll('[data-bp-collection-field-type]').forEach(refresh);
        updateOrderButtons();
        fields.addEventListener('change', (event) => {
            if (event.target.matches('[data-bp-collection-field-type]')) refresh(event.target);
        });
        fields.addEventListener('click', (event) => {
            const move = event.target.closest('[data-bp-collection-move]');
            if (move) {
                const row = move.closest('fieldset');
                const up = move.dataset.bpCollectionMove === 'up';
                const neighbor = up ? row.previousElementSibling : row.nextElementSibling;
                if (!neighbor) return;
                if (up) neighbor.before(row);
                else neighbor.after(row);
                updateOrderButtons();
                (move.disabled ? row.querySelector('[data-bp-collection-move="' + (up ? 'down' : 'up') + '"]') : move).focus();
                const label = row.querySelector('[name$="[label]"]').value.trim() || 'Field';
                status.textContent = label + ' moved to position ' + (Array.from(fields.children).indexOf(row) + 1) + '.';
                return;
            }
            if (!event.target.closest('[data-bp-collection-remove-field]')) return;
            event.target.closest('fieldset').remove();
            updateOrderButtons();
            add.disabled = false;
            add.focus();
        });
        add.disabled = fields.children.length >= maxFields;
        add.addEventListener('click', () => {
            if (fields.children.length >= maxFields) return;
            const field = template.content.firstElementChild.cloneNode(true);
            field.querySelectorAll('[name]').forEach((input) => { input.name = input.name.replace('__INDEX__', String(index)); });
            index++;
            fields.append(field);
            refresh(field.querySelector('[data-bp-collection-field-type]'));
            updateOrderButtons();
            add.disabled = fields.children.length >= maxFields;
            field.querySelector('input').focus();
        });
    });
}

function enhanceGridBlocks(builder) {
    const template = builder.querySelector('[data-bp-block-template]');
    builder.querySelectorAll('[data-bp-block-row]').forEach((row) => {
        if (row.querySelector('[data-bp-block-type]')?.value !== 'grid') return;
        const source = row.querySelector('[data-bp-grid-source]'), editor = row.querySelector('[data-bp-grid-editor]'), count = row.querySelector('[data-bp-grid-count]');
        if (!source || source.dataset.bpGridReady) return;
        source.dataset.bpGridReady = 'true';
        let cells;
        try { cells = JSON.parse(source.value); if (!Array.isArray(cells)) throw new Error(); }
        catch { return; } // Keep malformed source visible for correction; never discard it.
        if (cells.length === 0) { cells = [{type:'html',body:''}]; source.value = JSON.stringify(cells); }
        const read = () => Array.from(editor.children, (cell) => {
            const value = {};
            cell.querySelectorAll('[data-bp-cell-key]').forEach((field) => { value[field.dataset.bpCellKey] = field.type === 'checkbox' ? field.checked : field.value; });
            return value;
        });
        const save = () => { source.value = JSON.stringify(read()); source.dispatchEvent(new Event('input', {bubbles:true})); };
        const paint = () => {
            editor.replaceChildren(); count.value = String(cells.length || 1);
            (cells.length ? cells : [{type:'html',body:''}]).forEach((value, index) => {
                const cell = template.content.firstElementChild.cloneNode(true);
                cell.removeAttribute('data-bp-block-row'); cell.setAttribute('data-bp-grid-cell', '');
                cell.querySelector('.bp-reorder-actions')?.remove();
                cell.querySelector('[data-bp-block-field="grid"]')?.remove();
                cell.querySelector('[data-bp-block-type] option[value="grid"]')?.remove();
                cell.querySelector('[name="block_row_id[]"]')?.remove();
                cell.querySelectorAll('[name]').forEach((field) => {
                    const key = field.name.replace(/^block_/, '').replace(/\[\]$/, '').replace(/^plugin$/, 'plugin_block').replace(/^container_rows$/, 'container');
                    field.dataset.bpCellKey = key; field.removeAttribute('name');
                    if (Object.hasOwn(value, key)) {
                        const saved = typeof value[key] === 'boolean' ? (value[key] ? '1' : '0') : String(value[key]);
                        if ((key.startsWith('collection') || key === 'widget') && field instanceof HTMLSelectElement && saved && !Array.from(field.options).some((option) => option.value === saved)) {
                            field.add(new Option(saved + ' (saved)', saved));
                        }
                        if (field.type === 'checkbox') field.checked = saved === '1';
                        else field.value = saved;
                    }
                });
                // Template IDs must be unique across cells and added blocks.
                cell.querySelectorAll('[id]').forEach((element) => {
                    const old = element.id, id = `${old}-cell-${Date.now()}-${index}-${Math.random().toString(36).slice(2)}`;
                    cell.querySelectorAll('[for]').forEach((label) => { if (label.htmlFor === old) label.htmlFor = id; }); element.id = id;
                });
                const heading = document.createElement('strong'); heading.textContent = `Cell ${index + 1}`; cell.prepend(heading);
                const up = document.createElement('button'); up.type = 'button'; up.textContent = 'Move cell up'; up.disabled = index === 0;
                up.addEventListener('click', () => { cells = read(); [cells[index - 1], cells[index]] = [cells[index], cells[index - 1]]; paint(); save(); }); cell.append(up);
                cell.addEventListener('input', save);
                cell.addEventListener('change', (event) => {
                    if (event.target.matches('[data-bp-collection]')) refreshCollectionBlock(cell, true);
                    refreshBlockFields(cell);
                    save();
                });
                editor.append(cell); refreshBlockFields(cell);
            });
            enhanceSourceEditors(editor); enhanceGalleryLists(editor);
        };
        count.addEventListener('change', () => {
            const total = Math.max(1, Math.min(12, Number(count.value) || 1)); cells = read();
            if (total < cells.length && !window.confirm('Remove the last grid cells? Unsaved content in those cells will be removed.')) { count.value = String(cells.length); return; }
            cells = cells.slice(0, total); while (cells.length < total) cells.push({type:'html', body:''}); paint(); save();
        });
        source.addEventListener('change', () => { try { const next = JSON.parse(source.value); if (Array.isArray(next) && next.length >= 1 && next.length <= 12) { cells = next; paint(); } } catch { /* Server reports malformed JSON. */ } });
        paint();
    });
}

function enhanceContentEditors() {
    document.querySelectorAll('[data-bp-content-editor]').forEach((host) => {
        if (host.dataset.bpEditorEnhanced === 'true') {
            return;
        }

        const editor = host.querySelector('.uif-editor');
        const toolbar = editor?.querySelector('.uif-editor-toolbar');
        const mediaSource = host.querySelector('[data-bp-editor-media]');
        if (!editor || !toolbar || !mediaSource) {
            return;
        }

        const mediaAction = document.createElement('a');
        mediaAction.className = 'uif-editor-button bp-editor-toolbar-action';
        mediaAction.href = mediaSource.href;
        mediaAction.target = '_blank';
        mediaAction.rel = 'noopener';
        mediaAction.setAttribute('aria-label', 'Open image media library');
        mediaAction.setAttribute('title', 'Open image media library');
        const mediaLabel = document.createElement('span');
        mediaLabel.textContent = 'Media';
        mediaAction.append(mediaLabel);
        mediaAction.addEventListener('click', (event) => openEditorMedia(host, mediaSource, event));

        const focusButton = document.createElement('button');
        focusButton.type = 'button';
        focusButton.className = 'uif-editor-button bp-editor-toolbar-action bp-editor-focus-toggle';
        focusButton.setAttribute('aria-label', 'Focus mode');
        focusButton.setAttribute('aria-pressed', 'false');
        focusButton.setAttribute('title', 'Focus mode');
        const focusLabel = document.createElement('span');
        focusLabel.textContent = 'Focus';
        focusButton.append(focusLabel);
        focusButton.addEventListener('click', () => {
            setEditorFocusMode(editor, focusButton, !editor.classList.contains('bp-editor-focus-mode'));
        });

        const inlineMathButton = document.createElement('button');
        inlineMathButton.type = 'button';
        inlineMathButton.className = 'uif-editor-button bp-editor-toolbar-action';
        inlineMathButton.setAttribute('aria-label', 'Insert inline LaTeX');
        inlineMathButton.setAttribute('title', 'Insert inline LaTeX');
        inlineMathButton.innerHTML = '<span>Math</span>';
        inlineMathButton.addEventListener('click', () => insertEditorSnippet(host, 'inline-math'));

        const codeBlockButton = document.createElement('button');
        codeBlockButton.type = 'button';
        codeBlockButton.className = 'uif-editor-button bp-editor-toolbar-action';
        codeBlockButton.setAttribute('aria-label', 'Insert code block');
        codeBlockButton.setAttribute('title', 'Insert code block');
        codeBlockButton.innerHTML = '<span>Code block</span>';
        codeBlockButton.addEventListener('click', () => insertEditorSnippet(host, 'code-block'));

        host.querySelectorAll('[data-bp-editor-insert]').forEach((button) => {
            button.addEventListener('click', () => {
                insertEditorSnippet(host, button.getAttribute('data-bp-editor-insert'));
            });
        });

        toolbar.append(mediaAction, inlineMathButton, codeBlockButton, focusButton);
        host.dataset.bpEditorEnhanced = 'true';
    });
}

function copyText(value) {
    if (navigator.clipboard?.writeText) {
        return navigator.clipboard.writeText(value);
    }
    const fallback = document.createElement('textarea');
    fallback.value = value;
    fallback.setAttribute('readonly', '');
    fallback.style.position = 'fixed';
    fallback.style.opacity = '0';
    document.body.append(fallback);
    fallback.select();
    document.execCommand('copy');
    fallback.remove();
    return Promise.resolve();
}

function enhancePublicCodeBlocks() {
    document.querySelectorAll('.bp-public-body .bp-prose pre > code').forEach((code) => {
        const pre = code.parentElement;
        if (!(pre instanceof HTMLElement) || pre.parentElement?.classList.contains('bp-code-block')) {
            return;
        }

        const languageClass = Array.from(code.classList).find((className) => className.startsWith('language-'));
        const language = languageClass ? languageClass.slice('language-'.length) : 'Code';
        const wrapper = document.createElement('div');
        wrapper.className = 'bp-code-block';
        const header = document.createElement('div');
        header.className = 'bp-code-block-header';
        const label = document.createElement('span');
        label.textContent = language === 'Code' ? language : language.toUpperCase();
        const copy = document.createElement('button');
        copy.type = 'button';
        copy.className = 'bp-code-copy';
        copy.textContent = 'Copy';
        copy.setAttribute('aria-label', 'Copy code block');
        copy.addEventListener('click', async () => {
            await copyText(code.textContent || '');
            copy.textContent = 'Copied';
            window.setTimeout(() => {
                copy.textContent = 'Copy';
            }, 1600);
        });
        header.append(label, copy);
        pre.before(wrapper);
        wrapper.append(header, pre);
    });
}

function enhanceScrollableContent() {
    const scrollables = document.querySelectorAll(
        '.bp-table-wrap, .bp-collection-table, .bp-admin-body pre, .bp-public-body .bp-prose pre'
    );
    const listeners = new WeakMap();
    const observer = new ResizeObserver((entries) => entries.forEach(({target}) => listeners.get(target)?.()));
    scrollables.forEach((element) => {
        if (element.hasAttribute('tabindex')) return;
        const table = element.querySelector(':scope > table');
        const attributes = { tabindex: '0' };
        if (!element.hasAttribute('role')) attributes.role = 'region';
        if (!element.hasAttribute('aria-label') && !element.hasAttribute('aria-labelledby')) {
            const section = element.closest('section');
            const heading = section?.querySelector(':scope > header h2, :scope > h2')
                ?? element.closest('main')?.querySelector('h1');
            const title = heading?.textContent.trim();
            const caption = table?.caption?.textContent.trim();
            attributes['aria-label'] = caption || (title ? title + (table ? ' table' : ' code sample') : (table ? 'Table' : 'Code sample'));
        }
        const refresh = () => {
            const scrolls = element.clientWidth > 0 && element.clientHeight > 0
                && (element.scrollWidth > element.clientWidth || element.scrollHeight > element.clientHeight);
            for (const [name, value] of Object.entries(attributes)) {
                if (scrolls && !element.hasAttribute(name)) element.setAttribute(name, value);
                if (!scrolls && element.getAttribute(name) === value) element.removeAttribute(name);
            }
        };
        refresh();
        for (const target of [element, table].filter(Boolean)) {
            listeners.set(target, refresh);
            observer.observe(target);
        }
    });
}

function loadMathJaxWhenNeeded() {
    const prose = document.querySelector('.bp-public-body .bp-prose');
    const text = prose?.textContent || '';
    if (!prose || !/\\\([\s\S]+?\\\)|\\\[[\s\S]+?\\\]/.test(text) || document.querySelector('script[data-bp-mathjax]')) {
        return;
    }

    window.MathJax = window.MathJax || {
        tex: {
            inlineMath: [['\\(', '\\)']],
            displayMath: [['\\[', '\\]']],
        },
    };
    const script = document.createElement('script');
    script.src = 'https://cdn.jsdelivr.net/npm/mathjax@4.0.0/tex-mml-chtml.js';
    script.defer = true;
    script.dataset.bpMathjax = 'true';
    document.head.append(script);
}

function enhanceAifPanels() {
    document.querySelectorAll('[data-bp-aif-panel]').forEach((panel) => {
        if (panel.dataset.bpAifEnhanced === 'true') return;
        const form = panel.closest('form');
        const result = panel.querySelector('[data-bp-aif-result]');
        const endpoint = panel.getAttribute('data-endpoint') || '';
        if (!(form instanceof HTMLFormElement) || !(result instanceof HTMLElement) || !endpoint) return;

        const fieldValue = (name) => {
            const field = form.elements.namedItem(name);
            if (field instanceof HTMLSelectElement) return newPostTaxonomyInput(field)?.value ?? field.value;
            if (field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement) {
                return field.value;
            }
            if (name === 'body') {
                const textFields = form.querySelectorAll('[name^="body_text["], [name="block_body[]"], [data-bp-cell-key="body"]');
                return Array.from(textFields)
                    .filter(input => !input.closest('[data-bp-block-field][hidden]'))
                    .map(input => input.value)
                    .filter(Boolean)
                    .join(' ');
            }
            return '';
        };
        const setField = (name, value) => {
            const field = form.elements.namedItem(name);
            if (!(field instanceof HTMLInputElement || field instanceof HTMLTextAreaElement)) return false;
            field.value = Array.isArray(value) ? value.join(', ') : String(value ?? '');
            field.dispatchEvent(new Event('input', { bubbles: true }));
            field.focus();
            return true;
        };
        const renderSuggestions = (suggestions) => {
            result.replaceChildren();
            if (typeof suggestions.score === 'number') {
                const score = document.createElement('strong');
                score.className = 'bp-aif-score';
                score.textContent = `Content health ${suggestions.score}/100`;
                result.append(score);
            }
            if (Array.isArray(suggestions.checks)) {
                const list = document.createElement('ul');
                list.className = 'bp-aif-checks';
                suggestions.checks.forEach((check) => {
                    const item = document.createElement('li');
                    item.className = check.passed ? 'is-passed' : 'is-warning';
                    item.textContent = `${check.passed ? 'Pass' : 'Review'}: ${check.guidance || check.id}`;
                    list.append(item);
                });
                result.append(list);
            }
            const applyFields = new Set(['seo_title', 'seo_description', 'subtitle', 'tags', 'featured_image_alt']);
            Object.entries(suggestions).forEach(([name, value]) => {
                if (['score', 'checks', 'word_count'].includes(name)) return;
                const card = document.createElement('article');
                const label = document.createElement('strong');
                label.textContent = name.replaceAll('_', ' ');
                const output = document.createElement('p');
                output.textContent = typeof value === 'string' ? value : JSON.stringify(value, null, 2);
                card.append(label, output);
                if (applyFields.has(name) && form.elements.namedItem(name)) {
                    const apply = document.createElement('button');
                    apply.type = 'button';
                    apply.className = 'bp-button bp-button-secondary';
                    apply.textContent = `Apply ${name.replaceAll('_', ' ')}`;
                    apply.addEventListener('click', () => {
                        if (setField(name, value)) apply.textContent = 'Applied — review before saving';
                    });
                    card.append(apply);
                } else {
                    const copy = document.createElement('button');
                    copy.type = 'button';
                    copy.className = 'bp-button bp-button-secondary';
                    copy.textContent = 'Copy suggestion';
                    copy.addEventListener('click', async () => {
                        await copyText(output.textContent || '');
                        copy.textContent = 'Copied';
                    });
                    card.append(copy);
                }
                result.append(card);
            });
        };

        panel.addEventListener('click', async (event) => {
            const button = event.target.closest('[data-bp-aif-task]');
            if (!(button instanceof HTMLButtonElement)) return;
            syncContentEditorFields(form);
            const task = button.getAttribute('data-bp-aif-task') || '';
            const csrf = fieldValue('csrf_token');
            const body = new URLSearchParams({
                format: 'json',
                csrf_token: csrf,
                task,
                content_type: panel.getAttribute('data-content-type') || '',
                title: fieldValue('title'),
                body: fieldValue('body'),
                seo_title: fieldValue('seo_title'),
                seo_description: fieldValue('seo_description'),
                subtitle: fieldValue('subtitle'),
                category: fieldValue('category'),
                tags: fieldValue('tags'),
                featured_image: fieldValue('featured_image'),
                featured_image_alt: fieldValue('featured_image_alt'),
            });
            const buttons = Array.from(panel.querySelectorAll('[data-bp-aif-task]'));
            buttons.forEach((candidate) => { candidate.disabled = true; });
            button.textContent = 'Working…';
            result.hidden = false;
            result.classList.remove('is-error');
            result.textContent = 'Batoi AIF is preparing a suggestion.';
            try {
                const response = await fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
                    body: body.toString(),
                    credentials: 'same-origin',
                });
                const payload = await response.json();
                if (!response.ok || !payload.ok) throw new Error(payload.error || 'Batoi AIF request failed.');
                renderSuggestions(payload.suggestions || {});
                result.focus({ preventScroll: true });
            } catch (error) {
                result.classList.add('is-error');
                result.textContent = error instanceof Error ? error.message : 'Batoi AIF request failed.';
            } finally {
                buttons.forEach((candidate) => { candidate.disabled = false; });
                const labels = { content_health: 'Check content', seo_assist: 'Suggest SEO', summarize: 'Summarize', tags: 'Suggest tags', draft_content: 'Build outline' };
                button.textContent = labels[task] || 'Run again';
            }
        });
        panel.dataset.bpAifEnhanced = 'true';
    });
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-bp-slug-source]').forEach((source) => {
        const form = source.closest('form');
        const target = form?.querySelector('[data-bp-slug-target]');
        if (!(source instanceof HTMLInputElement) || !(target instanceof HTMLInputElement)) {
            return;
        }
        let automatic = target.value.trim() === '';
        const slugify = (value) => value
            .normalize('NFKD')
            .replace(/[\u0300-\u036f]/g, '')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '');
        source.addEventListener('input', () => {
            if (automatic) {
                target.value = slugify(source.value);
            }
        });
        target.addEventListener('input', () => {
            automatic = target.value.trim() === '';
        });
    });

    document.querySelectorAll('.bp-template-code-editor').forEach((editor) => {
        editor.disabled = false;
        editor.readOnly = false;
        editor.removeAttribute('disabled');
        editor.removeAttribute('readonly');
        editor.setAttribute('aria-readonly', 'false');
    });

    // Appended list rows must retain the same copy and confirmation behavior.
    document.addEventListener('click', async event => {
        const button = event.target.closest('button[data-copy-target]');
        if (!button) return;
        const target = document.getElementById(button.dataset.copyTarget);
        if (!(target instanceof HTMLInputElement) || !target.readOnly) return;

        let copied = false;
        try {
            await navigator.clipboard.writeText(target.value);
            copied = true;
        } catch {
            target.select();
            try { copied = document.execCommand('copy'); } catch { /* Leave the text selected. */ }
        }

        const label = button.querySelector('span');
        if (label && !label.hasAttribute('data-bp-original')) {
            label.dataset.bpOriginal = label.textContent;
            label.textContent = copied ? 'Copied' : 'Copy manually';
            window.setTimeout(() => {
                label.textContent = label.dataset.bpOriginal;
                delete label.dataset.bpOriginal;
            }, 1600);
        }
    });

    document.addEventListener('submit', event => {
        const message = event.target.dataset.confirm;
        if (message && !window.confirm(message)) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, true);

    document.querySelectorAll('[data-bp-template-draft]').forEach((editor) => {
        const source = editor.querySelector('textarea[name="source"]');
        const status = editor.querySelector('[data-bp-draft-status]');
        editor.querySelector('[data-bp-draft-save]').addEventListener('click', () => {
            if (!source.value.trim() || new TextEncoder().encode(source.value).length > 524288) {
                status.textContent = 'Enter template source no larger than 512 KiB.';
                source.focus();
                return;
            }
            try {
                const draft = JSON.parse(editor.dataset.bpTemplateDraft);
                draft.source = source.value;
                const url = URL.createObjectURL(new Blob([JSON.stringify(draft)], {type: 'application/json'}));
                const link = document.createElement('a');
                link.href = url;
                link.download = `${draft.base_theme}-${draft.template}.press-draft.json`;
                try {
                    link.click();
                    status.textContent = 'Draft download started. Prepare and sign the package to deploy it.';
                } finally {
                    setTimeout(() => URL.revokeObjectURL(url), 1000);
                }
            } catch {
                status.textContent = 'Unable to download the draft. Your edits are still in the editor.';
            }
        });
    });

    document.querySelectorAll('form[data-bp-code-submit]').forEach((form) => {
        const source = form.querySelector('textarea[name="source"]');
        const status = document.querySelector('[data-bp-save-status]');
        form.querySelector('[data-bp-source-download]')?.addEventListener('click', () => {
            const url = URL.createObjectURL(new Blob([source.value], {type: 'text/plain;charset=utf-8'}));
            const link = document.createElement('a');
            link.href = url;
            link.download = 'template-recovery.txt';
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        });
        let saving = false;
        form.addEventListener('submit', async (event) => {
            if (event.submitter?.hasAttribute('formaction')) return;
            if (!window.fetch || !window.TextEncoder) return; // Native POST remains supported.
            event.preventDefault();
            if (saving) return;
            saving = true;
            const submittedSource = source.value;
            let reference = '';
            try {
                const bytes = new TextEncoder().encode(submittedSource);
                let binary = '';
                for (let offset = 0; offset < bytes.length; offset += 0x8000) {
                    binary += String.fromCharCode(...bytes.subarray(offset, offset + 0x8000));
                }
                const data = new FormData(form);
                data.set('source_encoded', window.btoa(binary));
                data.delete('source');
                status.textContent = 'Saving… Keep this editor open.';
                // Do not follow hosting/login redirects: 301/302/303 can drop the
                // POST body, and a redirect must never be treated as a saved file.
                const response = await fetch(form.action, {method: 'POST', body: data, credentials: 'same-origin', redirect: 'error', headers: {'X-Press-Editor': '1'}});
                reference = response.headers.get('X-Request-ID') || '';
                if (response.redirected) throw new Error('The save request was redirected; saving is not confirmed.');
                if (!(response.headers.get('Content-Type') || '').toLowerCase().includes('application/json')) {
                    throw new Error('The server returned HTTP ' + response.status + ' instead of a save confirmation. Check the login session and hosting redirect/error logs.');
                }
                const result = await response.json();
                if (!response.ok || !result.ok) throw new Error(result.message || 'Save failed.');
                if (source.value !== submittedSource) {
                    status.textContent = 'The submitted version was saved. You have newer unsaved edits; save again to keep them.';
                } else if (result.location) window.location.assign(result.location);
            } catch (error) {
                status.textContent = 'Save was not confirmed. Your source remains here. Download it before reloading. ' + (error.message || '') + (reference ? ' Reference: ' + reference + '.' : '') + ' If hosting returned an error, ask the host to inspect the request and redirect chain.';
            } finally {
                saving = false;
                source.disabled = false;
            }
        });
    });

    document.querySelectorAll('[data-bp-reorder-list]').forEach((list) => {
        list.addEventListener('click', (event) => {
            const button = event.target.closest('[data-bp-move]');
            const row = button?.closest('.bp-reorder-row');
            if (!button || !row) {
                return;
            }
            const direction = button.getAttribute('data-bp-move');
            const sibling = direction === 'up' ? row.previousElementSibling : row.nextElementSibling;
            if (!sibling) {
                return;
            }
            if (direction === 'up') {
                list.insertBefore(row, sibling);
            } else {
                list.insertBefore(sibling, row);
            }
            row.querySelector('input, textarea')?.focus();
        });
    });

    document.querySelectorAll('[data-bp-page-blocks]').forEach((builder) => {
        const list = builder.querySelector('[data-bp-block-list]');
        const template = builder.querySelector('[data-bp-block-template]');
        const addType = builder.querySelector('[data-bp-add-block-type]');
        const refresh = refreshBlockFields;
        if (!(list instanceof HTMLElement) || !(template instanceof HTMLTemplateElement)) return;
        list.querySelectorAll('[data-bp-block-row]').forEach((row) => refresh(row));
        let nextRowId = 31;
        enhanceGridBlocks(builder);
        list.addEventListener('change', (event) => {
            const select = event.target.closest('[data-bp-block-type]');
            if (select) { refresh(select.closest('[data-bp-grid-cell], [data-bp-block-row]')); enhanceGridBlocks(builder); }
            if (event.target.matches('[name="block_container_rows[]"]')) refresh(event.target.closest('[data-bp-block-row]'));
            if (event.target.matches('[data-bp-collection]') && !event.target.closest('[data-bp-grid-cell]')) {
                refreshCollectionBlock(event.target.closest('[data-bp-block-row]'), true);
            }
        });
        list.addEventListener('click', (event) => {
            const remove = event.target.closest('[data-bp-remove-block]');
            const row = remove?.closest('[data-bp-block-row]');
            if (!remove || !row || list.querySelectorAll('[data-bp-block-row]').length === 1) return;
            row.remove();
        });
        builder.querySelector('[data-bp-add-block]')?.addEventListener('click', () => {
            const fragment = template.content.cloneNode(true);
            const row = fragment.querySelector('[data-bp-block-row]');
            if (!row) return;
            const suffix = `${Date.now()}-${Math.floor(Math.random() * 10000)}`;
            const rowId = String(nextRowId++);
            row.querySelector('[name="block_row_id[]"]').value = rowId;
            row.querySelector('[name="block_container_rows[]"]').value = rowId;
            row.querySelectorAll('[id]').forEach((element) => {
                const previousId = element.id;
                const nextId = `${previousId}-${suffix}`;
                row.querySelectorAll('[for]').forEach((label) => { if (label.getAttribute('for') === previousId) label.setAttribute('for', nextId); });
                element.id = nextId;
            });
            const select = row.querySelector('[data-bp-block-type]');
            if (select && addType) select.value = addType.value;
            refresh(row);
            if (list.children.length >= 30) return;
            list.append(row);
            refresh(row);
            enhanceGridBlocks(builder); enhanceSourceEditors(row); enhanceGalleryLists(row);
            row.querySelector('input, textarea, select')?.focus();
        });
    });

    enhanceMenuBuilder();
    enhanceCollectionSchema();
    enhancePublicCollections();
    enhanceContentEditors();
    enhanceSourceEditors(); enhanceGalleryLists();
    window.requestAnimationFrame(enhanceContentEditors);
    enhancePostTaxonomy();
    enhanceEditorRecovery();
    enhanceEditorMedia();
    enhanceAifPanels();
    enhancePublicCodeBlocks();
    enhanceScrollableContent();
    loadMathJaxWhenNeeded();
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }
        const activeEditor = document.querySelector('.uif-editor.bp-editor-focus-mode');
        activeEditor?.querySelector('.bp-editor-focus-toggle')?.click();
    });
});

// Navigation remains visible when JavaScript is unavailable.
document.addEventListener('DOMContentLoaded', () => {
    const toggle = document.querySelector('[data-bp-admin-nav-toggle]');
    const sidebar = document.getElementById('bp-admin-navigation');
    if (!toggle || !sidebar) return;
    const small = window.matchMedia('(max-width: 720px)');
    const close = document.querySelector('[data-bp-admin-nav-close]');
    const desktop = document.querySelector('[data-bp-sidebar-toggle]');
    const backdrop = document.querySelector('[data-bp-nav-backdrop]');
    const workspace = document.querySelector('.bp-admin-workspace');
    const account = document.querySelector('[data-bp-account]');
    const nav = sidebar.querySelector('.bp-admin-sidebar-nav');
    const current = nav?.querySelector('a[aria-current]');
    // Dashboard links include the installation path, even on nested admin routes.
    const storageKey = 'bp-sidebar-collapsed:' + sidebar.querySelector('a.bp-admin-brand, .bp-admin-sidebar-nav a')?.pathname;
    let collapsed = false;
    const revealCurrent = () => {
        if (!current || !nav.clientHeight) return;
        const bounds = nav.getBoundingClientRect();
        const item = current.getBoundingClientRect();
        const inset = Math.min(12, bounds.height / 4);
        if (item.top < bounds.top + inset) nav.scrollTop += item.top - bounds.top - inset;
        else if (item.bottom > bounds.bottom - inset) nav.scrollTop += item.bottom - bounds.bottom + inset;
    };
    const syncDesktop = () => {
        if (!desktop) return;
        desktop.hidden = small.matches;
        document.body.classList.toggle('bp-sidebar-collapsed', !small.matches && collapsed);
        desktop.setAttribute('aria-expanded', String(!collapsed));
        desktop.title = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
        desktop.setAttribute('aria-label', desktop.title);
        if (!small.matches && !collapsed) revealCurrent();
    };
    desktop?.addEventListener('click', () => {
        collapsed = !collapsed;
        syncDesktop();
        try { localStorage.setItem(storageKey, String(collapsed)); } catch { /* Storage is optional. */ }
    });

    const setOpen = (open) => {
        document.body.classList.toggle('bp-admin-nav-open', open);
        toggle.setAttribute('aria-expanded', String(open));
        if (workspace) workspace.inert = open;
        if (backdrop) backdrop.hidden = !open;
        if (open) {
            sidebar.setAttribute('role', 'dialog');
            sidebar.setAttribute('aria-label', 'Menu');
            sidebar.setAttribute('aria-modal', 'true');
            (close ?? current)?.focus({preventScroll: true});
            revealCurrent();
        } else {
            sidebar.removeAttribute('role');
            sidebar.removeAttribute('aria-label');
            sidebar.removeAttribute('aria-modal');
        }
    };
    const dismiss = () => {
        setOpen(false);
        toggle.focus();
    };
    const sync = () => {
        const focused = document.activeElement;
        const wasOpen = toggle.getAttribute('aria-expanded') === 'true';
        toggle.hidden = !small.matches;
        if (close) close.hidden = !small.matches;
        setOpen(false);
        syncDesktop();
        if (small.matches && (sidebar.contains(focused) || focused === desktop)) toggle.focus();
        if (!small.matches && (wasOpen || focused === toggle || focused === close || (collapsed && sidebar.contains(focused)))) {
            (desktop ?? current)?.focus({preventScroll: true});
        }
    };
    close?.addEventListener('click', dismiss);
    backdrop?.addEventListener('click', dismiss);
    document.body.classList.add('bp-admin-nav-ready');
    toggle.addEventListener('click', () => setOpen(true));
    const closeAccountOutside = event => {
        if (account?.open && !account.contains(event.target)) account.open = false;
    };
    document.addEventListener('focusin', closeAccountOutside);
    document.addEventListener('click', closeAccountOutside);
    document.addEventListener('keydown', (event) => {
        const open = toggle.getAttribute('aria-expanded') === 'true';
        if (event.key === 'Escape' && (open || account?.open)) {
            event.preventDefault();
            event.stopPropagation();
            if (open) dismiss();
            else {
                account.open = false;
                account.querySelector('summary')?.focus();
            }
        } else if (open && event.key === 'Tab') {
            const links = sidebar.querySelectorAll('a[href], button:not([hidden]):not(:disabled)');
            const first = links[0], last = links[links.length - 1];
            if (event.shiftKey ? event.target === first : event.target === last) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            }
        }
    }, true);
    const restore = () => {
        try { collapsed = localStorage.getItem(storageKey) === 'true'; } catch { /* Keep the in-memory preference. */ }
        sync();
    };
    small.addEventListener('change', sync);
    window.addEventListener('pageshow', event => {
        if (event.persisted) restore();
        else revealCurrent();
    });
    restore();
});

// Field IDs are authored explicitly; adding a row never changes existing submission keys.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-bp-form-builder]').forEach(builder => {
        const list = builder.querySelector('[data-bp-form-fields]');
        const add = builder.querySelector('[data-bp-add-form-field]');
        if (!list || !add) return;
        const sync = () => { add.disabled = list.children.length >= 20; };
        add.hidden = false;
        add.addEventListener('click', () => {
            if (list.children.length >= 20) return;
            const field = list.querySelector('fieldset')?.cloneNode(true);
            if (!field) return;
            field.querySelector('legend').textContent = `Field ${list.children.length + 1}`;
            field.querySelectorAll('input,textarea').forEach(input => { input.value = input.type === 'number' ? '254' : ''; });
            field.querySelectorAll('select').forEach(select => { select.selectedIndex = 0; });
            list.append(field);
            builder.querySelector('[data-bp-field-status]').textContent = `Field ${list.children.length} added. Enter a stable ID and label.`;
            field.querySelector('input')?.focus();
            sync();
        });
        sync();
    });
});

document.querySelectorAll('[data-bp-color-field]').forEach(field => {
    const hex = field.querySelector('input[type="text"]');
    const swatch = field.querySelector('input[type="color"]');
    swatch.addEventListener('input', () => { hex.value = swatch.value.toUpperCase(); });
    hex.addEventListener('input', () => {
        if (/^#[0-9a-f]{6}$/i.test(hex.value)) swatch.value = hex.value;
    });
});

document.querySelectorAll('[data-bp-widget-limit]').forEach(list => {
    const blank = list.querySelector('[data-bp-widget-empty]') || list.querySelector('template')?.content.firstElementChild;
    if (!blank) return;
    blank.remove();
    list.querySelector('template')?.remove();
    const buttons = document.querySelectorAll('[data-bp-add-widget]');
    const status = list.parentElement.querySelector('[data-bp-widget-count]');
    const limit = Number(list.dataset.bpWidgetLimit);
    let nextId = list.childElementCount;
    const update = () => {
        const count = list.childElementCount;
        const recent = list.querySelectorAll('select[name="widget_type[]"] option[value="recent_posts"]:checked');
        const required = recent.length === 1 ? recent[0].closest('[data-bp-widget-row]') : null;
        buttons.forEach(button => { button.hidden = count >= limit; });
        status.textContent = count + ' of ' + limit + ' widgets. Keep at least one Recent Posts widget.';
        for (const row of list.children) {
            row.querySelector('[data-bp-remove-widget]').hidden = row === required;
        }
    };
    const bind = row => {
        const editor = row.querySelector('.bp-editor-main');
        const type = row.querySelector('select[name="widget_type[]"]');
        const target = row.querySelector('select[name="widget_target[]"]');
        const title = row.querySelector('input[name="widget_title[]"]');
        const label = row.querySelector('[data-bp-widget-label]');
        title.required = true;
        row.addEventListener('invalid', () => { row.open = true; }, true);
        const describe = () => {
            label.textContent = title.value.trim() || type.selectedOptions[0].textContent;
            row.querySelector('[data-bp-widget-target]').textContent = target.selectedOptions[0].textContent;
        };
        const refresh = () => {
            row.querySelector('textarea[name="widget_body[]"]').required = type.value === 'html';
            row.querySelectorAll('[data-bp-widget-fields]').forEach(group => {
                group.hidden = !group.dataset.bpWidgetFields.split(' ').includes(type.value);
                group.querySelectorAll('[name^="widget_settings["]').forEach(field => { field.disabled = group.hidden; });
            });
            if (type.value === 'collection') refreshCollectionBlock(editor);
            describe();
        };
        type.addEventListener('change', () => { refresh(); update(); });
        title.addEventListener('input', describe);
        target.addEventListener('change', describe);
        row.querySelector('[data-bp-collection]')?.addEventListener('change', () => refreshCollectionBlock(editor, true));
        row.querySelector('[data-bp-remove-widget]').addEventListener('click', () => {
            if (!window.confirm('Remove “' + label.textContent + '” when you save the library?')) return;
            const next = row.nextElementSibling || row.previousElementSibling;
            row.remove();
            update();
            (next?.querySelector('summary') || buttons[0]).focus();
        });
        refresh();
    };
    list.querySelectorAll('[data-bp-widget-row]').forEach(bind);
    buttons.forEach(button => button.addEventListener('click', () => {
        if (list.childElementCount >= limit) return;
        const row = blank.cloneNode(true);
        const id = nextId++;
        row.removeAttribute('data-bp-widget-empty');
        row.querySelector('[name="widget_row_id[]"]').value = id;
        row.querySelectorAll('[name^="widget_settings["]').forEach(field => {
            field.name = field.name.replace(/^widget_settings\[\d+\]/, 'widget_settings[' + id + ']');
        });
        row.open = true;
        list.append(row);
        bind(row);
        enhanceGalleryLists(row);
        update();
        row.querySelector('select').focus();
    }));
    update();
});

// Only the authenticated Dashboard and Hosting Health include this CSRF-protected form.
document.addEventListener('DOMContentLoaded', () => {
    const form = document.querySelector('.bp-admin-workspace form[data-bp-health-tick]');
    if (!form || !window.fetch) return;
    const endpoint = new URL(form.action);
    if (endpoint.origin !== location.origin || !endpoint.pathname.endsWith('/admin/health/refresh')) return;
    const status = document.querySelector('[data-bp-health-progress]');
    let stopped = false;
    form.addEventListener('submit', () => { stopped = true; });
    const advance = async () => {
        if (stopped) return;
        if (document.hidden) {
            document.addEventListener('visibilitychange', advance, {once: true});
            return;
        }
        const data = new FormData(form);
        data.set('mode', 'due');
        try {
            const response = await fetch(form.action, {
                method: 'POST', credentials: 'same-origin', redirect: 'error', body: data,
            });
            if (!response.ok) throw new Error();
            const batch = await response.json();
            if (stopped) return;
            if (batch.in_progress) {
                if (status) status.textContent = 'Assessing public content · ' + batch.evaluated + ' of ' + batch.eligible;
                window.setTimeout(advance, 1200);
            } else if (status && batch.assessment_id !== form.dataset.assessment) {
                const link = document.createElement('a');
                const target = new URL(location.href);
                target.searchParams.delete('cursor');
                link.href = target.href;
                link.textContent = 'View updated assessment';
                document.querySelectorAll('[data-bp-health-outdated]').forEach(node => { node.hidden = true; });
                status.replaceChildren(link);
            }
        } catch {
            if (status) status.textContent = 'Automatic refresh paused. Retry manually or check back later.';
        }
    };
    window.setTimeout(advance, 1000);
});

document.addEventListener('DOMContentLoaded', () => {
    const refresh = document.querySelector('[data-bp-studio-refresh]');
    if (!refresh || !window.fetch || new URL(refresh.href).origin !== location.origin) return;
    const deadline = Date.now() + 430000;
    let editing = false;
    document.addEventListener('input', () => { editing = true; }, { once: true });
    async function check() {
        if (editing) return;
        if (Date.now() > deadline) {
            refresh.textContent = 'Check status again or restart in Studio';
            return;
        }
        if (!document.hidden) {
            try {
                const response = await fetch(refresh.href, {
                    credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                    headers: { 'X-Press-Studio-Status': '1' }
                });
                if (response.ok && (await response.json()).status !== 'Connecting' && !editing) {
                    location.replace(refresh.href);
                    return;
                }
            } catch { /* The manual refresh link remains available. */ }
        }
        window.setTimeout(check, 3000);
    }
    window.setTimeout(check, 3000);
});
