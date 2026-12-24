(() => {
    'use strict';
    const pager = document.querySelector('[data-bp-list]');
    const next = pager?.querySelector('[data-bp-list-next]');
    const rows = document.getElementById('bp-list-rows');
    if (!next || !rows || !window.fetch || !window.AbortController) return;

    const label = next.querySelector('span') || next;
    const message = pager.querySelector('[data-bp-list-error]');
    const restart = pager.querySelector('[data-bp-list-restart]');
    next.addEventListener('click', async (event) => {
        if (event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (next.hasAttribute('aria-disabled')) return;

        next.setAttribute('aria-disabled', 'true');
        label.textContent = 'Loading…';
        rows.setAttribute('aria-busy', 'true');
        message.textContent = '';
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 20000);
        try {
            const response = await fetch(next.href, {
                mode: 'same-origin', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
                headers: {'X-Press-List': pager.dataset.bpList, 'Accept': 'application/json'},
                signal: controller.signal
            });
            if (response.status === 409) {
                message.textContent = 'This list has changed. Refresh to see the latest results.';
                next.remove();
                restart.hidden = false;
                restart.focus();
                return;
            }
            if (!response.ok || !response.headers.get('Content-Type')?.includes('application/json')) {
                throw new Error('Unexpected list response');
            }
            const batch = await response.json();
            // Only the authenticated list renderer supplies escaped table rows.
            const incoming = document.createElement('tbody');
            incoming.innerHTML = batch.rows;
            const first = incoming.firstElementChild;
            if (!first || batch.start !== Number(pager.dataset.end) || batch.end !== batch.start + incoming.rows.length
                || (batch.next !== null && new URL(batch.next, location.href).origin !== location.origin)) {
                throw new Error('Invalid batch');
            }
            rows.append(...incoming.rows);
            pager.dataset.end = String(batch.end);
            pager.querySelector('[data-bp-list-end]').textContent = String(batch.end);
            if (batch.next) next.href = batch.next;
            else next.remove();
            restart.hidden = true;
            first.tabIndex = -1;
            first.focus({preventScroll: true});
            first.scrollIntoView({block: 'center', inline: 'nearest'});
        } catch {
            message.textContent = 'Unable to load results. Try again or refresh the list to check your session.';
            restart.hidden = false;
        } finally {
            clearTimeout(timeout);
            rows.removeAttribute('aria-busy');
            next.removeAttribute('aria-disabled');
            label.textContent = 'Load More';
        }
    });
})();
