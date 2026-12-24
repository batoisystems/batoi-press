(() => {
    const modeButton = document.querySelector('[data-bp-mode-toggle]');
    if (modeButton) {
        const root = document.documentElement;
        const system = window.matchMedia('(prefers-color-scheme: dark)');
        const isDark = () => root.dataset.bpColorMode === 'dark' || (root.dataset.bpColorMode === 'system' && system.matches);
        const updateLabel = () => modeButton.setAttribute('aria-pressed', String(isDark()));
        try {
            const saved = localStorage.getItem('bp-color-mode');
            if (saved === 'light' || saved === 'dark') root.dataset.bpColorMode = saved;
        } catch (_) { /* Storage is optional. */ }
        updateLabel();
        const menu = document.querySelector('[data-bp-primary-navigation] .bp-menu-list');
        if (menu) {
            const item = document.createElement('li');
            item.className = 'bp-menu-item';
            item.append(modeButton);
            menu.append(item);
        }
        modeButton.hidden = false;
        system.addEventListener?.('change', updateLabel);
        modeButton.addEventListener('click', () => {
            root.dataset.bpColorMode = isDark() ? 'light' : 'dark';
            try { localStorage.setItem('bp-color-mode', root.dataset.bpColorMode); } catch (_) { /* Storage is optional. */ }
            updateLabel();
        });
    }
    const scrollTop = document.querySelector('[data-bp-scroll-top]');
    if (scrollTop) {
        const update = () => { scrollTop.hidden = window.scrollY < 200; };
        update();
        window.addEventListener('scroll', update, {passive: true});
        scrollTop.addEventListener('click', () => {
            window.scrollTo({top: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'});
            document.querySelector('.bp-skip-link')?.focus({preventScroll:true});
        });
    }
    document.querySelectorAll('.bp-listing-page[data-bp-load-more]').forEach((listing) => {
        const grid = listing.querySelector(':scope > .bp-post-grid');
        const nav = listing.querySelector(':scope > .bp-pagination');
        if (!grid || !nav?.querySelector('a[rel="next"]') || location.protocol === 'file:') return;
        const status = document.createElement('p');
        status.setAttribute('role', 'status');
        nav.after(status);
        nav.addEventListener('click', async (event) => {
            const next = event.target.closest('a[rel="next"]');
            if (!next || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0) return;
            event.preventDefault();
            if (nav.hasAttribute('aria-busy')) return;
            nav.setAttribute('aria-busy', 'true');
            status.textContent = 'Loading posts…';
            const request = new AbortController();
            const timeout = setTimeout(() => request.abort(), 15000);
            try {
                const url = new URL(next.href);
                if (url.origin !== location.origin || url.protocol !== location.protocol) throw new Error('Invalid archive URL');
                const response = await fetch(url, {headers: {Accept: 'text/html'}, redirect: 'error', signal: request.signal});
                if (!response.ok || !response.headers.get('Content-Type')?.startsWith('text/html')) throw new Error('Request failed');
                const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
                const incoming = doc.querySelector('.bp-listing-page[data-bp-load-more]');
                const cards = incoming?.querySelectorAll(':scope > .bp-post-grid > .bp-post-card');
                const incomingNav = incoming?.querySelector(':scope > .bp-pagination');
                if (!cards?.length || !incomingNav) throw new Error('No archive results');
                const added = Array.from(cards, (card) => document.importNode(card, true));
                grid.append(...added);
                const moveFocus = document.activeElement === next;
                nav.replaceChildren(...document.importNode(incomingNav, true).childNodes);
                if (moveFocus) added[0].querySelector('h2 a')?.focus();
                status.textContent = cards.length === 1 ? 'One more post loaded.' : cards.length + ' more posts loaded.';
            } catch (_) {
                status.textContent = 'Could not load posts. Follow the link to open the next page.';
                next.textContent = 'Next page';
                next.removeAttribute('rel');
            } finally {
                clearTimeout(timeout);
                nav.removeAttribute('aria-busy');
            }
        });
    });

    const navigation = document.querySelector('[data-bp-primary-navigation]');
    const toggle = navigation?.querySelector('.bp-nav-toggle');
    const links = navigation?.querySelector('#bp-primary-links');
    if (toggle && links) {
        const mobile = window.matchMedia('(max-width: 760px)');
        const subToggle = ':scope > .bp-menu-item-control > .bp-submenu-toggle';
        const closeItem = (item) => {
            item.classList.remove('is-open');
            item.querySelectorAll('.is-open').forEach((child) => child.classList.remove('is-open'));
            item.querySelectorAll('.bp-submenu-toggle[aria-expanded="true"]').forEach((button) => {
                button.setAttribute('aria-expanded', 'false');
            });
        };
        const closeMenu = () => {
            toggle.setAttribute('aria-expanded', 'false');
            links.classList.remove('is-open');
            links.querySelectorAll('.bp-menu-list > .is-open').forEach(closeItem);
        };
        const openItem = (item) => {
            item.parentElement.querySelectorAll(':scope > .is-open').forEach(closeItem);
            item.classList.add('is-open');
            item.querySelector(subToggle).setAttribute('aria-expanded', 'true');
            if (mobile.matches || item.classList.contains('is-mega') || item.closest('.bp-submenu')) return;
            const panel = item.querySelector(':scope > [data-bp-submenu-panel]');
            panel.classList.remove('bp-align-end');
            if (panel.getBoundingClientRect().right > document.documentElement.clientWidth - 8) panel.classList.add('bp-align-end');
        };

        links.querySelectorAll('.bp-submenu-toggle').forEach((button) => {
            const item = button.closest('[data-bp-menu-item]');
            if (!item || !item.querySelector(':scope > [data-bp-submenu-panel]')) return;
            button.addEventListener('click', () => {
                if (item.classList.contains('is-open')) closeItem(item);
                else openItem(item);
            });
            button.addEventListener('keydown', (event) => {
                if (event.key !== 'ArrowDown') return;
                event.preventDefault();
                if (!item.classList.contains('is-open')) openItem(item);
                item.querySelector(':scope > [data-bp-submenu-panel] :is(a,button)')?.focus();
            });
            // Retain pointer hover on desktop, while Escape and an explicit click
            // can close the panel even while the pointer is still over the item.
            if (!item.closest('.bp-submenu')) {
                let timer;
                item.addEventListener('pointerenter', (event) => {
                    if (event.pointerType !== 'mouse' || mobile.matches || links.contains(document.activeElement)) return;
                    timer = setTimeout(() => {
                        if (!mobile.matches && !links.contains(document.activeElement)) openItem(item);
                    }, 160);
                });
                item.addEventListener('pointerleave', () => {
                    clearTimeout(timer);
                    if (!item.contains(document.activeElement) && !mobile.matches) closeItem(item);
                });
                item.addEventListener('pointerdown', () => clearTimeout(timer));
            }
        });
        toggle.addEventListener('click', () => {
            if (links.classList.contains('is-open')) return closeMenu();
            toggle.setAttribute('aria-expanded', 'true');
            links.classList.add('is-open');
        });
        links.addEventListener('click', (event) => {
            if (event.target.closest('a')) closeMenu();
        });
        document.addEventListener('click', (event) => {
            if (!navigation.contains(event.target)) closeMenu();
        });
        document.addEventListener('focusin', (event) => {
            if (!navigation.contains(event.target)) return closeMenu();
            links.querySelectorAll('.is-open').forEach((item) => {
                if (!item.contains(event.target)) closeItem(item);
            });
        });
        document.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') return;
            const item = event.target.closest?.('[data-bp-menu-item].is-open');
            if (item && links.contains(item)) {
                closeItem(item);
                item.querySelector(subToggle)?.focus();
            } else if (links.classList.contains('is-open')) {
                closeMenu();
                toggle.focus();
            } else closeMenu();
        });
        mobile.addEventListener?.('change', closeMenu);
        navigation.classList.add('bp-nav-ready');
    }

    document.querySelectorAll('[data-bp-quantity]').forEach((control) => {
        const input = control.querySelector('input');
        if (!(input instanceof HTMLInputElement)) return;
        control.querySelectorAll('button[data-step]').forEach((button) => {
            button.addEventListener('click', () => {
                const step = Number(button.getAttribute('data-step')) || 0;
                const minimum = Number(input.min || 1);
                const maximum = Number(input.max || 99);
                input.value = String(Math.max(minimum, Math.min(maximum, Number(input.value || minimum) + step)));
                input.dispatchEvent(new Event('change', { bubbles: true }));
            });
        });
    });

    document.querySelectorAll('[data-bp-swatch]').forEach((swatch) => {
        swatch.addEventListener('click', () => {
            const group = swatch.closest('.bp-swatches');
            group?.querySelectorAll('[data-bp-swatch]').forEach((item) => item.classList.remove('is-selected'));
            swatch.classList.add('is-selected');
        });
    });
})();
