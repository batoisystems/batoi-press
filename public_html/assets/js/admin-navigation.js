// Enhance existing, permission-filtered links. Searching does not send a request.
(() => {
    const trigger = document.querySelector('[data-bp-find-open]');
    const dialog = document.querySelector('.bp-finder');
    const sidebar = document.getElementById('bp-admin-navigation');
    if (!trigger || !dialog?.showModal || !sidebar) return;

    const field = dialog.querySelector('input');
    const status = dialog.querySelector('[role=status]');
    const destinations = dialog.querySelector('[data-bp-find-sections]');
    for (const link of sidebar.querySelectorAll('.bp-admin-sidebar-nav a')) {
        const result = document.createElement('a');
        result.href = link.href;
        result.textContent = link.querySelector('.bp-nav-label').textContent;
        result.prepend(link.querySelector('.bp-nav-icon').cloneNode(true));
        destinations.append(result);
    }
    const links = [...dialog.querySelectorAll('a')];
    const visible = () => links.filter(link => !link.hidden);
    const filter = () => {
        const query = field.value.trim();
        const words = query.toLowerCase().split(/\s+/);
        for (const link of links) {
            const resource = link.dataset.bpFindContent;
            if (resource) {
                link.hidden = !query;
                const url = new URL(link.href);
                url.searchParams.set('q', query);
                link.href = url.href;
                link.textContent = 'Search ' + resource + ' for “' + query + '”';
            } else {
                const label = link.textContent.toLowerCase();
                link.hidden = !words.every(word => label.includes(word));
            }
        }
        const results = visible();
        for (const link of links) link.classList.toggle('is-first', link === results[0]);
        status.textContent = results.length ? results.length + (results.length === 1 ? ' result' : ' results') +
            ' · Enter to open · Esc to close' : 'No matching tasks. Try another word.';
        dialog.querySelector('.bp-finder-results').scrollTop = 0;
    };
    const open = () => {
        field.value = '';
        filter();
        dialog.showModal();
        field.focus();
    };
    trigger.hidden = false;
    if (/Mac|iPhone|iPad/.test(navigator.platform)) trigger.querySelector('kbd').textContent = '⌘ K';
    trigger.addEventListener('click', open);
    field.addEventListener('input', filter);
    dialog.querySelector('[data-bp-find-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => {
        if (event.target.closest('a')) dialog.close();
    });
    dialog.addEventListener('keydown', event => {
        if (event.isComposing) return;
        const results = visible();
        if (event.key === 'Enter' && event.target === field) {
            event.preventDefault();
            results[0]?.click();
        }
        if (!['ArrowUp', 'ArrowDown'].includes(event.key) || !results.length) return;
        event.preventDefault();
        const index = results.indexOf(event.target);
        const next = index === -1 && event.key === 'ArrowUp' ? results.length - 1
            : index + (event.key === 'ArrowDown' ? 1 : -1);
        (results[next] || field).focus();
    });
    document.addEventListener('keydown', event => {
        if (event.defaultPrevented || event.isComposing || event.altKey || event.shiftKey ||
            !(event.metaKey || event.ctrlKey) || event.key.toLowerCase() !== 'k' ||
            event.target.closest('input, textarea, select, [contenteditable], [role="textbox"]') ||
            document.querySelector('dialog[open]') || document.body.classList.contains('bp-admin-nav-open')) return;
        event.preventDefault();
        open();
    });
})();

(() => {
    const jump = document.querySelector('[data-bp-settings-jump]');
    if (!jump) return;
    const sections = [...jump.form.querySelectorAll('section[id^="settings-"]')];
    for (const section of sections) {
        jump.add(new Option(section.querySelector('h2').textContent, section.id));
    }
    jump.closest('label').hidden = false;
    jump.addEventListener('change', () => {
        const section = document.getElementById(jump.value);
        if (section) {
            jump.value = '';
            history.replaceState(null, '', '#' + section.id);
            section.scrollIntoView({block: 'start'});
            section.focus({preventScroll: true});
        }
    });
})();

// Narrow admin tables can stack cells when every value has one unambiguous heading.
for (const wrapper of document.querySelectorAll('main .bp-table-wrap:not(.bp-list-wrap)')) {
    if (wrapper.closest('[contenteditable], .uif-editor, dialog')) continue;
    const table = wrapper.querySelector(':scope > table.bp-table');
    if (table?.tHead?.rows.length !== 1 || table.tBodies.length !== 1) continue;
    const headers = Array.from(table.tHead.rows[0].cells);
    const rows = Array.from(table.tBodies[0].rows);
    const merged = cell => cell.colSpan !== 1 || cell.rowSpan !== 1;
    if (!headers.length || !rows.length || headers.some(cell => merged(cell) || !cell.textContent.trim()) ||
        rows.some(row => row.cells.length !== headers.length || Array.from(row.cells).some(merged))) continue;
    const titles = headers.map(cell => cell.textContent.trim());
    for (const row of rows) {
        for (const cell of row.cells) cell.dataset.bpColumn = titles[cell.cellIndex];
    }
    wrapper.classList.add('bp-labelled-table');
}
