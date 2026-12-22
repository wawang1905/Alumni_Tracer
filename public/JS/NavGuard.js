/* ==========================================================================
   GradVision — Shared Navigation Guard & Route Normalizer (window.NavGuard)
   Prevents unnecessary full-page reloads when clicking the currently active
   sidebar or topbar link across Developer, Head Admin, Coordinator, and Alumni.
   ========================================================================== */
(function (global) {
    'use strict';

    if (global.NavGuard) {
        return;
    }

    const NAV_LINK_SELECTOR = [
        '.sidebar-menu .menu-item[href]',
        '.sidebar-header a[href]',
        '.coordinator-nav .nav-item[href]',
        '.coord-brand-link[href]',
        '.alumni-menu .alumni-menu-item[href]',
        '.alumni-brand[href]',
        '.alumni-topbar-brand[href]',
        '.alumni-dropdown-item[href]',
        '.developer-nav .developer-nav-item[href]',
        '.developer-brand a[href]',
        '.dev-cmd-item[href]'
    ].join(', ');

    function normalizePathname(pathname) {
        let p = String(pathname || '/').trim();
        // Collapse repeated slashes and remove trailing slash (except root '/')
        p = p.replace(/\/{2,}/g, '/');
        if (p.length > 1 && p.endsWith('/')) {
            p = p.slice(0, -1);
        }
        return p.toLowerCase();
    }

    function normalizeSearch(search) {
        const raw = String(search || '').trim();
        if (!raw || raw === '?') return '';
        try {
            const params = new URLSearchParams(raw);
            const entries = [];
            params.forEach((value, key) => {
                // Ignore cache-busting query params when comparing routes
                if (key === '_t' || key === 'ts' || key === 'v') return;
                entries.push([key.toLowerCase(), String(value)]);
            });
            entries.sort((a, b) => (a[0] === b[0] ? a[1].localeCompare(b[1]) : a[0].localeCompare(b[0])));
            return entries.map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`).join('&');
        } catch {
            return raw.replace(/^\?/, '').toLowerCase();
        }
    }

    function parseNormalized(targetHref) {
        if (!targetHref || typeof targetHref !== 'string') return null;
        const trimmed = targetHref.trim();
        if (!trimmed || trimmed.startsWith('javascript:') || trimmed.startsWith('mailto:') || trimmed.startsWith('tel:')) {
            return null;
        }
        try {
            const url = new URL(trimmed, global.location.href);
            return {
                origin: url.origin.toLowerCase(),
                pathname: normalizePathname(url.pathname),
                search: normalizeSearch(url.search),
                hash: String(url.hash || '').toLowerCase(),
                href: url.href
            };
        } catch {
            return null;
        }
    }

    /**
     * Returns true when targetHref resolves to the exact page currently being viewed
     * (same origin, normalized pathname, and normalized query parameters).
     */
    function isSamePage(targetHref) {
        const target = parseNormalized(targetHref);
        const current = parseNormalized(global.location.href);
        if (!target || !current) return false;
        return (
            target.origin === current.origin &&
            target.pathname === current.pathname &&
            target.search === current.search
        );
    }

    /**
     * Close mobile sidebar drawers gently if user taps the already-active item on mobile.
     */
    function closeMobileNavDrawers() {
        if (typeof global.closeSidebarMenu === 'function') {
            try { global.closeSidebarMenu(); } catch { /* ignore */ }
        }
        const devShell = document.querySelector('.developer-shell.mobile-nav-open');
        if (devShell) devShell.classList.remove('mobile-nav-open');
        document.body.classList.remove('alumni-nav-open', 'sidebar-open', 'mobile-sidebar-open');
    }

    /**
     * Programmatic navigation helper used by command palettes and onclick handlers.
     */
    function navigate(targetHref) {
        if (!targetHref) return false;
        if (isSamePage(targetHref)) {
            closeMobileNavDrawers();
            return false;
        }
        global.location.href = targetHref;
        return true;
    }

    // Single capturing delegated click guard across all portal sidebars & brand links
    document.addEventListener('click', (event) => {
        if (event.defaultPrevented) return;
        // Respect middle-click, right-click, and open-in-new-tab modifiers
        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const link = event.target && typeof event.target.closest === 'function'
            ? event.target.closest(NAV_LINK_SELECTOR)
            : null;
        if (!link) return;

        if (link.hasAttribute('download')) return;
        const targetAttr = (link.getAttribute('target') || '').trim().toLowerCase();
        if (targetAttr && targetAttr !== '_self') return;

        const href = link.getAttribute('href');
        if (!href) return;

        if (isSamePage(href)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            closeMobileNavDrawers();
        }
    }, true);

    global.NavGuard = {
        normalizePathname,
        normalizeSearch,
        isSamePage,
        navigate,
        closeMobileNavDrawers
    };
})(window);
