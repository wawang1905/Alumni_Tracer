/* ==========================================================================
   USTP Alumni Tracer — Head Admin Progressive UX Enhancements
   1. Groups sidebar menu items into scannable categories (preserving all
      existing DOM nodes, data-page attributes, and onclick handlers).
   2. Enhances topbar with USTP institutional pill, placeholder name cleanup,
      and Quick Jump (Ctrl+K) trigger.
   3. Provides a keyboard-accessible Command Palette (Ctrl+K / Cmd+K) for
      instant cross-module navigation and contextual quick actions.
   ========================================================================== */
(function initHeadAdminUX() {
    const NAV_GROUPS = [
        { label: 'Overview', pages: ['dashboard'] },
        { label: 'Academic & Directory', pages: ['alumni', 'coordinators', 'colleges', 'departments'] },
        { label: 'Operations', pages: ['events', 'news', 'surveys', 'payments', 'reports'] },
    ];

    const QUICK_COMMANDS = [
        { title: 'Dashboard', desc: 'Institutional tracer overview & KPIs', icon: 'fa-tachometer-alt', href: 'Dashboard.html', keywords: 'home overview stats analytics kpi' },
        { title: 'Alumni Management', desc: 'Browse, import, and manage alumni records', icon: 'fa-users', href: 'AlumniManagement.html', keywords: 'graduates directory students excel import' },
        { title: 'Coordinators', desc: 'Manage college coordinator accounts & scopes', icon: 'fa-user-tie', href: 'Coordinators.html', keywords: 'staff accounts assign college' },
        { title: 'Colleges', desc: 'Manage university colleges and codes', icon: 'fa-building-columns', href: 'Colleges.html', keywords: 'academic units faculty' },
        { title: 'Departments', desc: 'Manage degree programs and departments', icon: 'fa-network-wired', href: 'Departments.html', keywords: 'courses programs curriculum' },
        { title: 'Events', desc: 'Schedule and manage campus & alumni events', icon: 'fa-calendar-alt', href: 'Events.html', keywords: 'calendar announcements homecoming' },
        { title: 'News', desc: 'Publish news and updates to alumni feed', icon: 'fa-newspaper', href: 'News.html', keywords: 'posts articles announcements' },
        { title: 'Surveys', desc: 'Build tracer surveys, cycles & reports', icon: 'fa-file-alt', href: 'Surveys.html', keywords: 'questionnaire tracer responses reports' },
        { title: 'Payments', desc: 'Verify alumni transactions & receipts', icon: 'fa-receipt', href: 'Payments.html', keywords: 'fees billing verification' },
        { title: 'Reports', desc: 'Analytics, survey reports & exports', icon: 'fa-chart-line', href: 'Reports.html', keywords: 'analytics charts export wizard summary pdf excel' },
    ];

    function enhanceSidebar() {
        const sidebarMenu = document.querySelector('.sidebar-menu');
        if (!sidebarMenu || sidebarMenu.dataset.haGrouped === 'true') return;

        // Upgrade sidebar brand title gracefully
        const brandTitle = document.querySelector('.sidebar-header h2');
        if (brandTitle && (brandTitle.textContent.trim().toLowerCase() === 'gradvision' || brandTitle.textContent.trim().toLowerCase() === 'ustp tracer')) {
            brandTitle.textContent = 'Alumni Tracer';
        }

        const existingItems = Array.from(sidebarMenu.querySelectorAll('.menu-item'));
        const itemByPage = new Map();
        existingItems.forEach((item) => {
            const page = (item.getAttribute('data-page') || '').trim().toLowerCase();
            const label = item.querySelector('span')?.textContent?.trim() || item.textContent.trim();
            if (label && !item.getAttribute('title')) {
                item.setAttribute('title', label);
            }
            if (page && item.style.display !== 'none') {
                itemByPage.set(page, item);
            }
        });

        const frag = document.createDocumentFragment();
        const placed = new Set();

        NAV_GROUPS.forEach((group) => {
            const matched = group.pages
                .map((p) => itemByPage.get(p))
                .filter((el) => Boolean(el));

            if (!matched.length) return;

            const heading = document.createElement('div');
            heading.className = 'ha-nav-section-label';
            heading.textContent = group.label;
            frag.appendChild(heading);

            matched.forEach((el) => {
                placed.add(el);
                frag.appendChild(el);
            });
        });

        // Append any remaining visible items not in predefined groups
        existingItems.forEach((el) => {
            if (!placed.has(el)) {
                frag.appendChild(el);
            }
        });

        sidebarMenu.appendChild(frag);
        sidebarMenu.dataset.haGrouped = 'true';
    }

    function enhanceTopbar() {
        const topBar = document.querySelector('.top-bar');
        if (!topBar || topBar.dataset.haEnhanced === 'true') return;

        // Replace stale demo names immediately until live session hydrates
        const staffNameEl = topBar.querySelector('.staff-name');
        if (staffNameEl) {
            const txt = staffNameEl.textContent.trim().toLowerCase();
            if (txt === 'staff user' || txt === '') {
                staffNameEl.textContent = 'Head Admin';
            }
        }

        // Add subtle institutional pill beside page title
        const pageTitle = topBar.querySelector('.page-title');
        if (pageTitle && !pageTitle.querySelector('.ha-topbar-breadcrumb')) {
            const pill = document.createElement('span');
            pill.className = 'ha-topbar-breadcrumb';
            pill.innerHTML = '<i class="fas fa-shield-halved" aria-hidden="true"></i><span>Head Admin</span>';
            pageTitle.prepend(pill);
        }

        // Wrap right-side controls with Quick Jump (Ctrl+K) trigger
        const staffInfo = topBar.querySelector('.staff-info');
        if (staffInfo && !topBar.querySelector('.ha-cmd-trigger')) {
            const rightGroup = document.createElement('div');
            rightGroup.className = 'ha-topbar-right-group';

            const cmdBtn = document.createElement('button');
            cmdBtn.type = 'button';
            cmdBtn.className = 'ha-cmd-trigger';
            cmdBtn.setAttribute('aria-label', 'Quick jump menu (Ctrl+K)');
            cmdBtn.innerHTML = '<i class="fas fa-search" aria-hidden="true"></i><span>Quick Jump…</span><kbd>Ctrl K</kbd>';
            cmdBtn.addEventListener('click', openCommandPalette);

            staffInfo.parentNode.insertBefore(rightGroup, staffInfo);
            rightGroup.appendChild(cmdBtn);
            rightGroup.appendChild(staffInfo);
        }

        topBar.dataset.haEnhanced = 'true';
    }

    // ── Command Palette (Ctrl + K) ──────────────────────────────────────────
    let cmdOverlay = null;
    let cmdInput = null;
    let cmdList = null;
    let activeIdx = 0;
    let currentItems = [];

    function buildCommandPalette() {
        if (cmdOverlay) return;
        cmdOverlay = document.createElement('div');
        cmdOverlay.className = 'ha-cmd-overlay';
        cmdOverlay.hidden = true;
        cmdOverlay.setAttribute('role', 'dialog');
        cmdOverlay.setAttribute('aria-modal', 'true');
        cmdOverlay.setAttribute('aria-label', 'Quick Navigation Command Palette');
        cmdOverlay.innerHTML = `
            <div class="ha-cmd-dialog">
                <div class="ha-cmd-input-row">
                    <i class="fas fa-bolt" aria-hidden="true"></i>
                    <input type="text" class="ha-cmd-input" placeholder="Jump to any Head Admin module or action…" autocomplete="off" />
                    <button type="button" class="ha-cmd-esc">ESC</button>
                </div>
                <div class="ha-cmd-list"></div>
                <div class="ha-cmd-foot">
                    <span><kbd>↑</kbd> <kbd>↓</kbd> Navigate &nbsp;&middot;&nbsp; <kbd>Enter</kbd> Open</span>
                    <span>USTP Alumni Tracer &middot; Head Admin</span>
                </div>
            </div>
        `;
        document.body.appendChild(cmdOverlay);

        cmdInput = cmdOverlay.querySelector('.ha-cmd-input');
        cmdList = cmdOverlay.querySelector('.ha-cmd-list');

        cmdOverlay.addEventListener('click', (e) => {
            if (e.target === cmdOverlay) closeCommandPalette();
        });
        cmdOverlay.querySelector('.ha-cmd-esc')?.addEventListener('click', closeCommandPalette);

        cmdInput.addEventListener('input', () => {
            activeIdx = 0;
            renderCommandList(cmdInput.value);
        });

        cmdInput.addEventListener('keydown', (e) => {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (currentItems.length) {
                    activeIdx = (activeIdx + 1) % currentItems.length;
                    updateActiveRow();
                }
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (currentItems.length) {
                    activeIdx = (activeIdx - 1 + currentItems.length) % currentItems.length;
                    updateActiveRow();
                }
            } else if (e.key === 'Enter') {
                e.preventDefault();
                if (currentItems[activeIdx]) {
                    executeCommand(currentItems[activeIdx]);
                }
            } else if (e.key === 'Escape') {
                e.preventDefault();
                closeCommandPalette();
            }
        });
    }

    function getContextualActions() {
        const actions = [];
        if (typeof window.openCreateEventModal === 'function') {
            actions.push({ title: 'Create New Event', desc: 'Open event composer on this page', icon: 'fa-plus-circle', action: () => window.openCreateEventModal(), keywords: 'add new event schedule' });
        }
        if (typeof window.openSurveyComposer === 'function') {
            actions.push({ title: 'Create Survey Form', desc: 'Start a new alumni tracer survey', icon: 'fa-file-circle-plus', action: () => window.openSurveyComposer(), keywords: 'add new survey form' });
        }
        if (typeof window.openReportWizardModal === 'function') {
            actions.push({ title: 'Generate Survey Report', desc: 'Open report export wizard', icon: 'fa-file-export', action: () => window.openReportWizardModal(), keywords: 'export pdf excel word report' });
        }
        const toggleBtn = document.querySelector('.sidebar-toggle, .sidebar-toggle-btn');
        if (toggleBtn) {
            actions.push({ title: 'Toggle Sidebar', desc: 'Collapse or expand left navigation', icon: 'fa-bars', action: () => toggleBtn.click(), keywords: 'collapse expand menu' });
        }
        return actions;
    }

    function renderCommandList(query = '') {
        if (!cmdList) return;
        const q = String(query || '').trim().toLowerCase();
        const actions = getContextualActions();
        const all = [
            ...actions.map((a) => ({ ...a, group: 'Quick Actions' })),
            ...QUICK_COMMANDS.map((c) => ({ ...c, group: 'Modules' })),
        ];

        currentItems = q === ''
            ? all
            : all.filter((item) => {
                const hay = `${item.title} ${item.desc} ${item.keywords || ''}`.toLowerCase();
                return hay.includes(q);
            });

        if (!currentItems.length) {
            cmdList.innerHTML = '<div class="ha-cmd-empty">No matching modules or actions found.</div>';
            return;
        }

        let html = '';
        let lastGroup = '';
        currentItems.forEach((item, idx) => {
            if (item.group !== lastGroup) {
                html += `<div class="ha-cmd-group-title">${item.group}</div>`;
                lastGroup = item.group;
            }
            const activeCls = idx === activeIdx ? ' is-active' : '';
            html += `
                <button type="button" class="ha-cmd-item${activeCls}" data-cmd-idx="${idx}">
                    <span class="ha-cmd-item-icon"><i class="fas ${item.icon}" aria-hidden="true"></i></span>
                    <span class="ha-cmd-item-copy">
                        <strong>${item.title}</strong>
                        <small>${item.desc}</small>
                    </span>
                    <i class="fas fa-arrow-right ha-cmd-item-arrow" aria-hidden="true"></i>
                </button>
            `;
        });

        cmdList.innerHTML = html;
        cmdList.querySelectorAll('.ha-cmd-item').forEach((btn) => {
            btn.addEventListener('click', () => {
                const idx = Number(btn.dataset.cmdIdx);
                if (currentItems[idx]) executeCommand(currentItems[idx]);
            });
            btn.addEventListener('mouseenter', () => {
                activeIdx = Number(btn.dataset.cmdIdx);
                updateActiveRow();
            });
        });
    }

    function updateActiveRow() {
        if (!cmdList) return;
        cmdList.querySelectorAll('.ha-cmd-item').forEach((btn, idx) => {
            btn.classList.toggle('is-active', idx === activeIdx);
            if (idx === activeIdx) {
                btn.scrollIntoView({ block: 'nearest' });
            }
        });
    }

    function executeCommand(item) {
        closeCommandPalette();
        if (typeof item.action === 'function') {
            item.action();
        } else if (item.href) {
            if (window.NavGuard) {
                window.NavGuard.navigate(item.href);
            } else {
                window.location.href = item.href;
            }
        }
    }

    function openCommandPalette() {
        buildCommandPalette();
        activeIdx = 0;
        cmdInput.value = '';
        renderCommandList('');
        cmdOverlay.hidden = false;
        requestAnimationFrame(() => cmdInput.focus());
    }

    function closeCommandPalette() {
        if (cmdOverlay) cmdOverlay.hidden = true;
    }

    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
            e.preventDefault();
            if (cmdOverlay && !cmdOverlay.hidden) {
                closeCommandPalette();
            } else {
                openCommandPalette();
            }
        }
    });

    document.addEventListener('DOMContentLoaded', () => {
        // Run right after StaffCommon.js initStaffSidebarCollapse()
        enhanceSidebar();
        enhanceTopbar();
    });
})();
