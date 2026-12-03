// Keyboard quick-jump palette (Cmd+K / Ctrl+K) for signed-in pages (#49).
// Indexes only links already authorized and rendered in the current page's
// navigation, so RBAC, workspace scoping and disabled features are respected
// automatically with zero extra server requests.

const dialog = document.querySelector('[data-quick-jump]');

if (dialog instanceof HTMLDialogElement) {
    const input = dialog.querySelector('[data-quick-jump-input]');
    const list = dialog.querySelector('[data-quick-jump-list]');
    const triggers = document.querySelectorAll('[data-quick-jump-open]');
    const closeBtn = dialog.querySelector('[data-quick-jump-close]');

    /** @type {Array<{label: string, group: string, href: string}>} */
    let entries = [];
    let filtered = [];
    let activeIndex = 0;

    const collectEntries = () => {
        const seen = new Set();
        const found = [];
        const add = (link, group) => {
            const href = link.getAttribute('href');
            const label = (link.textContent || '').replace(/✓/g, '').trim();
            if (!href || !label || href.startsWith('#') || href.startsWith('mailto:') || link.target === '_blank') {
                return;
            }
            const key = href + '|' + label.toLowerCase();
            if (seen.has(key)) {
                return;
            }
            seen.add(key);
            found.push({ label, group, href });
        };

        document.querySelectorAll('.project-primary-tabs a').forEach((a) => add(a, 'Project'));
        document.querySelectorAll('.project-nav-group').forEach((details) => {
            const group = details.querySelector('.project-nav-label')?.textContent?.trim() || 'Project';
            details.querySelectorAll('.project-nav-links a').forEach((a) => add(a, group));
        });
        document.querySelectorAll('.audit-tools-bar a').forEach((a) => add(a, 'Site audit tools'));
        document.querySelectorAll('#app-navigation .nav a').forEach((a) => add(a, 'Workspace'));

        return found;
    };

    const render = () => {
        if (!list) return;
        list.innerHTML = '';
        if (filtered.length === 0) {
            const empty = document.createElement('li');
            empty.className = 'quick-jump-empty';
            empty.textContent = 'No matching sections.';
            list.append(empty);
            return;
        }
        filtered.forEach((item, idx) => {
            const li = document.createElement('li');
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', idx === activeIndex ? 'true' : 'false');
            const a = document.createElement('a');
            a.href = item.href;
            a.className = 'quick-jump-item' + (idx === activeIndex ? ' is-active' : '');
            const title = document.createElement('span');
            title.className = 'quick-jump-label';
            title.textContent = item.label;
            const badge = document.createElement('span');
            badge.className = 'quick-jump-group';
            badge.textContent = item.group;
            a.append(title, badge);
            a.addEventListener('mouseenter', () => {
                activeIndex = idx;
                updateActive();
            });
            li.append(a);
            list.append(li);
        });
    };

    const updateActive = () => {
        if (!list) return;
        list.querySelectorAll('li').forEach((li, idx) => {
            const selected = idx === activeIndex;
            li.setAttribute('aria-selected', selected ? 'true' : 'false');
            const a = li.querySelector('a');
            if (a) a.classList.toggle('is-active', selected);
        });
        list.querySelector('.quick-jump-item.is-active')?.scrollIntoView({ block: 'nearest' });
    };

    const filter = (query) => {
        const q = query.trim().toLowerCase();
        filtered = q === ''
            ? entries.slice(0, 14)
            : entries.filter((e) => e.label.toLowerCase().includes(q) || e.group.toLowerCase().includes(q)).slice(0, 14);
        activeIndex = 0;
        render();
    };

    const open = () => {
        entries = collectEntries();
        if (input instanceof HTMLInputElement) {
            input.value = '';
        }
        filter('');
        if (!dialog.open) {
            dialog.showModal();
        }
        if (input instanceof HTMLInputElement) {
            input.focus();
        }
    };

    triggers.forEach((btn) => btn.addEventListener('click', open));
    closeBtn?.addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            dialog.close();
        }
    });

    if (input instanceof HTMLInputElement) {
        input.addEventListener('input', () => filter(input.value));
        input.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                if (filtered.length > 0) {
                    activeIndex = (activeIndex + 1) % filtered.length;
                    updateActive();
                }
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                if (filtered.length > 0) {
                    activeIndex = (activeIndex - 1 + filtered.length) % filtered.length;
                    updateActive();
                }
            } else if (event.key === 'Enter' && filtered[activeIndex]) {
                event.preventDefault();
                location.assign(filtered[activeIndex].href);
            }
        });
    }

    document.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            if (dialog.open) {
                dialog.close();
            } else {
                open();
            }
        }
    });
}
