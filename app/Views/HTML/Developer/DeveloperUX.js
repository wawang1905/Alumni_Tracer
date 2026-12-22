/* ==========================================================================
   GRADVISION DEVELOPER CONSOLE — UX ENHANCEMENTS (GROUPED NAV + CTRL+K)
   ========================================================================== */

(function initDeveloperUX() {
    const NAV_GROUPS = [
        { label: 'Console', hrefs: ['Overview.html', 'SystemMonitoring.html'] },
        { label: 'Administration', hrefs: ['UserManagement.html', 'SchoolInfo.html'] },
        { label: 'Infrastructure', hrefs: ['BackupRestore.html'] }
    ];

    const QUICK_LINKS = [
        { label: 'Developer Overview', href: 'Overview.html', icon: 'fa-gauge-high', group: 'Console' },
        { label: 'System Monitoring', href: 'SystemMonitoring.html', icon: 'fa-chart-line', group: 'Console' },
        { label: 'User Management', href: 'UserManagement.html', icon: 'fa-user-shield', group: 'Administration' },
        { label: 'School & Campus Info', href: 'SchoolInfo.html', icon: 'fa-school', group: 'Administration' },
        { label: 'Backup & Restore', href: 'BackupRestore.html', icon: 'fa-database', group: 'Infrastructure' }
    ];

    function groupSidebarNav() {
        const nav = document.querySelector('.developer-nav');
        if (!nav || nav.dataset.grouped === '1') return;

        const itemsByHref = new Map();
        nav.querySelectorAll('.developer-nav-item[href]').forEach((a) => {
            itemsByHref.set(a.getAttribute('href'), a);
        });

        // Remove any existing labels to rebuild cleanly
        nav.querySelectorAll('.developer-nav-label').forEach((el) => el.remove());

        const fragment = document.createDocumentFragment();
        const placed = new Set();

        NAV_GROUPS.forEach((grp) => {
            const matched = grp.hrefs.map((h) => itemsByHref.get(h)).filter(Boolean);
            if (matched.length === 0) return;

            const lbl = document.createElement('div');
            lbl.className = 'developer-nav-label';
            lbl.textContent = grp.label;
            fragment.appendChild(lbl);

            matched.forEach((item) => {
                placed.add(item);
                fragment.appendChild(item);
            });
        });

        // Keep any remaining hidden/extra links intact at the bottom
        itemsByHref.forEach((item) => {
            if (!placed.has(item)) {
                fragment.appendChild(item);
            }
        });

        nav.innerHTML = '';
        nav.appendChild(fragment);
        nav.dataset.grouped = '1';
    }

    function mountCommandPalette() {
        const topbar = document.querySelector('.developer-topbar');
        const userEl = topbar ? topbar.querySelector('.developer-user') : null;
        if (topbar && userEl && !document.getElementById('devCmdTrigger')) {
            const rightWrap = document.createElement('div');
            rightWrap.className = 'developer-topbar-right';

            const trigger = document.createElement('button');
            trigger.type = 'button';
            trigger.id = 'devCmdTrigger';
            trigger.className = 'dev-cmd-trigger';
            trigger.innerHTML = '<i class="fas fa-search" aria-hidden="true"></i><span>Quick jump…</span><kbd>Ctrl K</kbd>';
            trigger.addEventListener('click', openCmdPalette);

            topbar.insertBefore(rightWrap, userEl);
            rightWrap.appendChild(trigger);
            rightWrap.appendChild(userEl);
        }

        if (document.getElementById('devCmdBackdrop')) return;

        const backdrop = document.createElement('div');
        backdrop.id = 'devCmdBackdrop';
        backdrop.className = 'dev-cmd-backdrop';
        backdrop.innerHTML = `
            <div class="dev-cmd-dialog" role="dialog" aria-modal="true" aria-label="Quick Jump">
                <div class="dev-cmd-input-row">
                    <i class="fas fa-terminal" aria-hidden="true"></i>
                    <input type="text" id="devCmdInput" class="dev-cmd-input" placeholder="Jump to a Developer Console page..." autocomplete="off">
                </div>
                <div id="devCmdList" class="dev-cmd-list"></div>
            </div>
        `;
        backdrop.addEventListener('click', (e) => {
            if (e.target === backdrop) closeCmdPalette();
        });
        document.body.appendChild(backdrop);

        const input = document.getElementById('devCmdInput');
        if (input) {
            input.addEventListener('input', () => renderCmdItems(input.value));
            input.addEventListener('keydown', handleCmdKeydown);
        }
    }

    let selectedIdx = 0;
    let currentFiltered = QUICK_LINKS.slice();

    function renderCmdItems(query = '') {
        const listEl = document.getElementById('devCmdList');
        if (!listEl) return;
        const q = String(query || '').trim().toLowerCase();
        currentFiltered = q
            ? QUICK_LINKS.filter((item) => `${item.label} ${item.group}`.toLowerCase().includes(q))
            : QUICK_LINKS.slice();

        if (selectedIdx >= currentFiltered.length) selectedIdx = 0;

        if (currentFiltered.length === 0) {
            listEl.innerHTML = '<div style="padding:18px;text-align:center;color:#64748b;font-size:13px;">No matching pages.</div>';
            return;
        }

        listEl.innerHTML = currentFiltered.map((item, idx) => `
            <a class="dev-cmd-item${idx === selectedIdx ? ' is-selected' : ''}" href="${item.href}">
                <span class="dev-cmd-item-left">
                    <i class="fas ${item.icon}" aria-hidden="true"></i>
                    <span>${item.label}</span>
                </span>
                <span class="dev-cmd-item-group">${item.group}</span>
            </a>
        `).join('');
    }

    function openCmdPalette() {
        const backdrop = document.getElementById('devCmdBackdrop');
        const input = document.getElementById('devCmdInput');
        if (!backdrop) return;
        selectedIdx = 0;
        if (input) input.value = '';
        renderCmdItems('');
        backdrop.classList.add('open');
        setTimeout(() => { if (input) input.focus(); }, 20);
    }

    function closeCmdPalette() {
        const backdrop = document.getElementById('devCmdBackdrop');
        if (backdrop) backdrop.classList.remove('open');
    }

    function handleCmdKeydown(e) {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (currentFiltered.length > 0) {
                selectedIdx = (selectedIdx + 1) % currentFiltered.length;
                renderCmdItems(e.target.value);
            }
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (currentFiltered.length > 0) {
                selectedIdx = (selectedIdx - 1 + currentFiltered.length) % currentFiltered.length;
                renderCmdItems(e.target.value);
            }
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const target = currentFiltered[selectedIdx];
            if (target) {
                closeCmdPalette();
                if (window.NavGuard) {
                    window.NavGuard.navigate(target.href);
                } else {
                    window.location.href = target.href;
                }
            }
        }
    }

    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            const backdrop = document.getElementById('devCmdBackdrop');
            if (backdrop && backdrop.classList.contains('open')) {
                closeCmdPalette();
            } else {
                openCmdPalette();
            }
        } else if (e.key === 'Escape') {
            const backdrop = document.getElementById('devCmdBackdrop');
            if (backdrop && backdrop.classList.contains('open')) {
                closeCmdPalette();
                return;
            }
            document.querySelectorAll('.modal.open').forEach((m) => m.classList.remove('open'));
        }
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            groupSidebarNav();
            mountCommandPalette();
        });
    } else {
        groupSidebarNav();
        mountCommandPalette();
    }
})();
