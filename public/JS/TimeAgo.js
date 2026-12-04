/* ==========================================================================
   GradVision — Shared Dynamic "Time Ago" Utility (window.TimeAgo)
   - Accurate Asia/Manila (UTC+8) parsing & exact tooltip formatting
   - Auto-updates all [data-time-ago] DOM elements every 30s with 0 API calls
   ========================================================================== */
(function (global) {
    'use strict';

    if (global.TimeAgo) {
        return;
    }

    const MANILA_TZ = 'Asia/Manila';

    function escapeAttr(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    /**
     * Parse ISO-8601 or PostgreSQL timestamp string accurately.
     * Naive timestamps (without explicit offset) are interpreted as Asia/Manila (+08:00).
     */
    function parseTimestamp(raw) {
        if (!raw) return null;
        if (raw instanceof Date) return Number.isNaN(raw.getTime()) ? null : raw;

        let str = String(raw).trim();
        if (!str) return null;

        // Convert PostgreSQL space separator to T: "2026-12-04 10:50:00+08" -> "2026-12-04T10:50:00+08"
        if (/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}/.test(str)) {
            str = str.replace(/\s+/, 'T');
        }
        // Normalize "+00" or "+08" short offsets to "+00:00" / "+08:00"
        if (/[+-]\d{2}$/.test(str)) {
            str += ':00';
        }
        // If no timezone indicator at all, treat as UTC (Supabase PostgreSQL stores CURRENT_TIMESTAMP in UTC)
        if (!/(Z|[+-]\d{2}:\d{2})$/i.test(str)) {
            str += 'Z';
        }

        const date = new Date(str);
        return Number.isNaN(date.getTime()) ? null : date;
    }

    /**
     * Format exact Philippine Time (Asia/Manila) for tooltips and detail views.
     */
    function formatExactManila(raw) {
        const date = parseTimestamp(raw);
        if (!date) return '';
        try {
            return new Intl.DateTimeFormat('en-PH', {
                timeZone: MANILA_TZ,
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: 'numeric',
                minute: '2-digit',
                hour12: true,
            }).format(date) + ' PHT';
        } catch {
            return date.toLocaleString();
        }
    }

    /**
     * Compute human-readable relative time from a publication timestamp.
     */
    function format(raw, nowMs = Date.now()) {
        const date = parseTimestamp(raw);
        if (!date) return '';

        const diffSec = Math.floor((nowMs - date.getTime()) / 1000);
        if (diffSec < 60) return 'Just now';

        const diffMin = Math.floor(diffSec / 60);
        if (diffMin < 60) {
            return diffMin === 1 ? '1 minute ago' : `${diffMin} minutes ago`;
        }

        const diffHr = Math.floor(diffMin / 60);
        if (diffHr < 24) {
            return diffHr === 1 ? '1 hour ago' : `${diffHr} hours ago`;
        }

        const diffDay = Math.floor(diffHr / 24);
        if (diffDay === 1) return 'Yesterday';
        if (diffDay < 7) return `${diffDay} days ago`;

        const diffWeek = Math.floor(diffDay / 7);
        if (diffDay < 30) {
            return diffWeek === 1 ? '1 week ago' : `${diffWeek} weeks ago`;
        }

        const diffMonth = Math.floor(diffDay / 30);
        if (diffDay < 365) {
            return diffMonth === 1 ? '1 month ago' : `${diffMonth} months ago`;
        }

        const diffYear = Math.floor(diffDay / 365);
        return diffYear === 1 ? '1 year ago' : `${diffYear} years ago`;
    }

    /**
     * Render a self-updating <time> element with Asia/Manila exact tooltip.
     * options: { prefix?: string, className?: string }
     */
    function render(raw, options = {}) {
        const date = parseTimestamp(raw);
        if (!date) return '';
        const prefix = options.prefix || '';
        const className = options.className ? ` ${options.className}` : '';
        const exact = formatExactManila(date);
        const rel = format(date);
        const iso = date.toISOString();
        return `<time class="relative-time${escapeAttr(className)}" datetime="${escapeAttr(iso)}" data-time-ago="${escapeAttr(iso)}" data-prefix="${escapeAttr(prefix)}" title="${escapeAttr(exact)}">${escapeAttr(prefix + rel)}</time>`;
    }

    /**
     * Refresh all live [data-time-ago] elements on the page without any server calls.
     */
    function refreshAll() {
        const nowMs = Date.now();
        document.querySelectorAll('[data-time-ago]').forEach((el) => {
            const raw = el.getAttribute('data-time-ago');
            const prefix = el.getAttribute('data-prefix') || '';
            const label = format(raw, nowMs);
            if (label) {
                el.textContent = prefix + label;
            }
        });
    }

    // Auto-update every 30 seconds and when returning to the tab
    setInterval(refreshAll, 30000);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            refreshAll();
        }
    });

    global.TimeAgo = {
        parseTimestamp,
        formatExactManila,
        format,
        render,
        refreshAll,
    };
})(window);
