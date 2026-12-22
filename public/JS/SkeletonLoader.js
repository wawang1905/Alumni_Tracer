/* ==========================================================================
   GradVision — Shared Dynamic Skeleton Loader Utility (window.SkeletonLoader)
   Reusable across Developer, Head Admin (Staff), Coordinator, and Alumni UIs
   ========================================================================== */
(function (global) {
    'use strict';

    if (global.SkeletonLoader) {
        return;
    }

    const WIDTH_PATTERNS = [
        ['78%', '56%', '68%', '48%', '72%', '60%', '52%'],
        ['64%', '82%', '54%', '74%', '50%', '66%', '44%'],
        ['86%', '48%', '70%', '62%', '76%', '52%', '58%'],
        ['70%', '66%', '60%', '80%', '46%', '72%', '50%'],
        ['58%', '74%', '82%', '52%', '68%', '62%', '48%']
    ];

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function resolveEl(target) {
        if (!target) return null;
        if (typeof target === 'string') {
            return document.getElementById(target) || document.querySelector(target);
        }
        return target instanceof Element ? target : null;
    }

    /**
     * Inline shimmer bar for stat numbers, titles, badges, etc.
     */
    function inline(width = '56px', height = '1em') {
        return `<span class="sk-inline" aria-hidden="true" style="width:${width};height:${height};"></span>`;
    }

    /**
     * Table skeleton rows (<tr>...</tr>) matching column counts & cell shapes.
     * options: { avatarCol?: number, badgeCols?: number[], actionCol?: boolean, doubleLineCols?: number[] }
     */
    function tableRows(colCount = 5, rowCount = 5, options = {}) {
        const cols = Math.max(1, Number(colCount) || 5);
        const rows = Math.max(1, Number(rowCount) || 5);
        const avatarCol = Number.isInteger(options.avatarCol) ? options.avatarCol : -1;
        const badgeCols = Array.isArray(options.badgeCols) ? options.badgeCols : [];
        const doubleLineCols = Array.isArray(options.doubleLineCols) ? options.doubleLineCols : [];
        const actionCol = options.actionCol === true;

        let html = '';
        for (let r = 0; r < rows; r++) {
            const widths = WIDTH_PATTERNS[r % WIDTH_PATTERNS.length];
            html += '<tr class="sk-table-row" aria-hidden="true">';
            for (let c = 0; c < cols; c++) {
                const w = widths[c % widths.length];
                if (actionCol && c === cols - 1) {
                    html += '<td><div class="sk-cell-actions">'
                        + '<span class="sk-btn" style="width:30px;height:28px;"></span>'
                        + '<span class="sk-btn" style="width:30px;height:28px;"></span>'
                        + '</div></td>';
                } else if (c === avatarCol) {
                    html += '<td><div class="sk-cell-row">'
                        + '<span class="sk-circle" style="width:34px;height:34px;"></span>'
                        + '<div class="sk-cell-stack" style="flex:1;">'
                        + `<span class="sk-line sk-line-sm" style="width:${w};"></span>`
                        + '<span class="sk-line sk-line-xs" style="width:45%;"></span>'
                        + '</div></div></td>';
                } else if (badgeCols.includes(c)) {
                    html += '<td><span class="sk-pill" style="width:74px;"></span></td>';
                } else if (doubleLineCols.includes(c)) {
                    html += '<td><div class="sk-cell-stack">'
                        + `<span class="sk-line sk-line-sm" style="width:${w};"></span>`
                        + '<span class="sk-line sk-line-xs" style="width:46%;"></span>'
                        + '</div></td>';
                } else {
                    html += `<td><span class="sk-line sk-line-sm" style="width:${w};"></span></td>`;
                }
            }
            html += '</tr>';
        }
        return html;
    }

    /**
     * Card skeletons for batches, colleges, departments, events, surveys, etc.
     * options: { variant?: 'batch'|'event'|'survey'|'college'|'department'|'generic', wrapGrid?: boolean }
     */
    function cards(count = 4, options = {}) {
        const n = Math.max(1, Number(count) || 4);
        const variant = options.variant || 'generic';
        const wrapGrid = options.wrapGrid === true;
        let items = '';

        for (let i = 0; i < n; i++) {
            if (variant === 'batch') {
                items += '<div class="sk-card" aria-hidden="true">'
                    + '<div class="sk-card-header">'
                    + '<div class="sk-card-title-group">'
                    + '<span class="sk-box" style="width:42px;height:42px;border-radius:10px;"></span>'
                    + '<div class="sk-cell-stack" style="flex:1;">'
                    + '<span class="sk-line sk-line-lg" style="width:55%;"></span>'
                    + '<span class="sk-line sk-line-xs" style="width:38%;"></span>'
                    + '</div></div>'
                    + '<span class="sk-pill" style="width:68px;"></span>'
                    + '</div>'
                    + '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:4px;">'
                    + '<span class="sk-box" style="height:52px;"></span>'
                    + '<span class="sk-box" style="height:52px;"></span>'
                    + '</div>'
                    + '<div class="sk-card-footer">'
                    + '<span class="sk-line sk-line-xs" style="width:45%;"></span>'
                    + '<span class="sk-btn" style="width:92px;height:30px;"></span>'
                    + '</div></div>';
            } else if (variant === 'event') {
                items += '<div class="sk-card" aria-hidden="true">'
                    + '<div class="sk-card-header">'
                    + '<span class="sk-pill" style="width:88px;"></span>'
                    + '<span class="sk-pill" style="width:64px;"></span>'
                    + '</div>'
                    + '<span class="sk-line sk-line-lg" style="width:76%;"></span>'
                    + '<span class="sk-line sk-line-sm" style="width:92%;"></span>'
                    + '<span class="sk-line sk-line-sm" style="width:64%;"></span>'
                    + '<div class="sk-card-footer">'
                    + '<span class="sk-line sk-line-xs" style="width:42%;"></span>'
                    + '<span class="sk-btn" style="width:104px;height:32px;"></span>'
                    + '</div></div>';
            } else if (variant === 'survey') {
                items += '<div class="sk-card" aria-hidden="true">'
                    + '<div class="sk-card-header">'
                    + '<span class="sk-line sk-line-lg" style="width:68%;"></span>'
                    + '<span class="sk-pill" style="width:76px;"></span>'
                    + '</div>'
                    + '<span class="sk-line sk-line-sm" style="width:95%;"></span>'
                    + '<span class="sk-line sk-line-sm" style="width:72%;"></span>'
                    + '<div class="sk-card-footer">'
                    + '<span class="sk-line sk-line-xs" style="width:36%;"></span>'
                    + '<span class="sk-btn" style="width:116px;height:34px;"></span>'
                    + '</div></div>';
            } else {
                items += '<div class="sk-card" aria-hidden="true">'
                    + '<div class="sk-card-header">'
                    + '<div class="sk-card-title-group">'
                    + '<span class="sk-box" style="width:38px;height:38px;border-radius:10px;"></span>'
                    + '<div class="sk-cell-stack" style="flex:1;">'
                    + '<span class="sk-line sk-line-md" style="width:68%;"></span>'
                    + '<span class="sk-line sk-line-xs" style="width:42%;"></span>'
                    + '</div></div>'
                    + '<span class="sk-pill" style="width:60px;"></span>'
                    + '</div>'
                    + '<span class="sk-line sk-line-sm" style="width:88%;"></span>'
                    + '<div class="sk-card-footer">'
                    + '<span class="sk-line sk-line-xs" style="width:40%;"></span>'
                    + '<span class="sk-btn" style="width:86px;height:30px;"></span>'
                    + '</div></div>';
            }
        }

        return wrapGrid ? `<div class="sk-cards-grid" aria-hidden="true">${items}</div>` : items;
    }

    /**
     * News / social feed post skeletons
     */
    function feedPosts(count = 3, options = {}) {
        const n = Math.max(1, Number(count) || 3);
        const withMedia = options.withMedia !== false;
        let html = '';
        for (let i = 0; i < n; i++) {
            html += '<div class="sk-feed-card" aria-hidden="true">'
                + '<div class="sk-card-header">'
                + '<div class="sk-card-title-group">'
                + '<span class="sk-circle" style="width:42px;height:42px;"></span>'
                + '<div class="sk-cell-stack" style="flex:1;">'
                + '<span class="sk-line sk-line-sm" style="width:38%;"></span>'
                + '<span class="sk-line sk-line-xs" style="width:24%;"></span>'
                + '</div></div>'
                + '<span class="sk-pill" style="width:72px;"></span>'
                + '</div>'
                + '<span class="sk-line sk-line-lg" style="width:66%;"></span>'
                + '<span class="sk-line sk-line-sm" style="width:96%;"></span>'
                + '<span class="sk-line sk-line-sm" style="width:82%;"></span>'
                + (withMedia && i === 0 ? '<span class="sk-box sk-feed-media"></span>' : '')
                + '<div class="sk-card-footer">'
                + '<span class="sk-line sk-line-xs" style="width:28%;"></span>'
                + '<span class="sk-btn" style="width:94px;height:30px;"></span>'
                + '</div></div>';
        }
        return html;
    }

    /**
     * Activity / notification / audit log list items
     */
    function activityList(count = 4) {
        const n = Math.max(1, Number(count) || 4);
        let items = '';
        for (let i = 0; i < n; i++) {
            const w1 = WIDTH_PATTERNS[i % WIDTH_PATTERNS.length][0];
            const w2 = WIDTH_PATTERNS[i % WIDTH_PATTERNS.length][1];
            items += '<div class="sk-activity-item" aria-hidden="true">'
                + '<span class="sk-circle" style="width:34px;height:34px;"></span>'
                + '<div class="sk-cell-stack" style="flex:1;">'
                + `<span class="sk-line sk-line-sm" style="width:${w1};"></span>`
                + `<span class="sk-line sk-line-xs" style="width:${w2};"></span>`
                + '</div>'
                + '<span class="sk-line sk-line-xs" style="width:54px;"></span>'
                + '</div>';
        }
        return `<div class="sk-activity-list" aria-hidden="true">${items}</div>`;
    }

    /**
     * KPI / Stat card grid
     */
    function kpiCards(count = 4) {
        const n = Math.max(1, Number(count) || 4);
        let items = '';
        for (let i = 0; i < n; i++) {
            items += '<div class="sk-stat-card" aria-hidden="true">'
                + '<div class="sk-card-header">'
                + '<span class="sk-line sk-line-xs" style="width:52%;"></span>'
                + '<span class="sk-circle" style="width:32px;height:32px;"></span>'
                + '</div>'
                + '<span class="sk-line sk-line-xl" style="width:42%;"></span>'
                + '<span class="sk-line sk-line-xs" style="width:68%;"></span>'
                + '</div>';
        }
        return `<div class="sk-kpi-grid" aria-hidden="true">${items}</div>`;
    }

    /**
     * Chart skeleton overlay HTML
     */
    function chartHtml(type = 'bar') {
        if (type === 'donut' || type === 'pie') {
            return '<div class="sk-chart-donut-wrap" aria-hidden="true">'
                + '<div class="sk-box sk-chart-donut"><div class="sk-chart-donut-hole"></div></div>'
                + '<div class="sk-chart-legend">'
                + '<span class="sk-line sk-line-sm" style="width:110px;"></span>'
                + '<span class="sk-line sk-line-sm" style="width:92px;"></span>'
                + '<span class="sk-line sk-line-sm" style="width:104px;"></span>'
                + '<span class="sk-line sk-line-sm" style="width:82px;"></span>'
                + '</div></div>';
        }
        const heights = ['42%', '74%', '58%', '86%', '64%', '78%', '50%'];
        const bars = heights.map((h) => `<span class="sk-box sk-chart-bar" style="height:${h};"></span>`).join('');
        const labels = heights.map(() => '<span class="sk-line sk-line-xs" style="width:32px;"></span>').join('');
        return `<div class="sk-chart-bars" aria-hidden="true">${bars}</div>`
            + `<div class="sk-chart-axis" aria-hidden="true">${labels}</div>`;
    }

    /**
     * Form / Modal skeleton
     */
    function form(fieldCount = 4, options = {}) {
        const n = Math.max(1, Number(fieldCount) || 4);
        const twoCol = options.twoCol === true;
        const showActions = options.actions !== false;
        let fieldsHtml = '';
        for (let i = 0; i < n; i++) {
            fieldsHtml += '<div class="sk-field">'
                + '<span class="sk-line sk-line-xs" style="width:34%;"></span>'
                + '<span class="sk-input"></span>'
                + '</div>';
        }
        const body = twoCol ? `<div class="sk-form-grid-2">${fieldsHtml}</div>` : fieldsHtml;
        const actions = showActions
            ? '<div class="sk-form-actions">'
                + '<span class="sk-btn" style="width:88px;"></span>'
                + '<span class="sk-btn" style="width:112px;"></span>'
                + '</div>'
            : '';
        return `<div class="sk-form" aria-hidden="true">${body}${actions}</div>`;
    }

    /**
     * Profile page skeleton
     */
    function profile() {
        return '<div class="sk-profile-shell" aria-hidden="true">'
            + '<div class="sk-profile-hero">'
            + '<span class="sk-circle" style="width:84px;height:84px;"></span>'
            + '<div class="sk-cell-stack" style="flex:1;max-width:340px;">'
            + '<span class="sk-line sk-line-lg" style="width:65%;"></span>'
            + '<span class="sk-line sk-line-sm" style="width:48%;"></span>'
            + '<span class="sk-pill" style="width:92px;margin-top:4px;"></span>'
            + '</div></div>'
            + '<div class="sk-profile-sections">'
            + `<div class="sk-card"><span class="sk-line sk-line-md" style="width:48%;"></span>${form(4, { actions: false })}</div>`
            + `<div class="sk-card"><span class="sk-line sk-line-md" style="width:54%;"></span>${form(4, { actions: false })}</div>`
            + '</div></div>';
    }

    /**
     * Survey detail / response viewer skeleton
     */
    function responseDetail(questionCount = 4) {
        const n = Math.max(1, Number(questionCount) || 4);
        let qHtml = '';
        for (let i = 0; i < n; i++) {
            qHtml += '<div class="sk-card" style="padding:16px;" aria-hidden="true">'
                + '<span class="sk-line sk-line-md" style="width:64%;"></span>'
                + '<span class="sk-line sk-line-sm" style="width:90%;"></span>'
                + '<span class="sk-line sk-line-sm" style="width:52%;"></span>'
                + '</div>';
        }
        return '<div class="sk-cell-stack" style="gap:14px;" aria-hidden="true">'
            + '<div class="sk-card" style="padding:18px;">'
            + '<span class="sk-line sk-line-xl" style="width:48%;"></span>'
            + '<span class="sk-line sk-line-sm" style="width:72%;"></span>'
            + '</div>'
            + qHtml
            + '</div>';
    }

    /**
     * Calendar / events grid skeleton
     */
    function calendarGrid(cellCount = 14) {
        const n = Math.max(7, Number(cellCount) || 14);
        let cells = '';
        for (let i = 0; i < n; i++) {
            cells += '<div class="sk-cal-cell" aria-hidden="true">'
                + '<span class="sk-line sk-line-xs" style="width:22px;"></span>'
                + (i % 3 === 0 ? '<span class="sk-pill" style="width:82%;height:16px;"></span>' : '')
                + '</div>';
        }
        return cells;
    }

    /**
     * Pagination bar skeleton
     */
    function pagination() {
        return '<div class="sk-pagination" aria-hidden="true">'
            + '<span class="sk-line sk-line-xs" style="width:140px;"></span>'
            + '<div class="sk-pagination-btns">'
            + '<span class="sk-btn" style="width:72px;height:30px;"></span>'
            + '<span class="sk-btn" style="width:32px;height:30px;"></span>'
            + '<span class="sk-btn" style="width:72px;height:30px;"></span>'
            + '</div></div>';
    }

    /**
     * Mount skeleton HTML into a container
     */
    function mount(target, html) {
        const el = resolveEl(target);
        if (!el) return null;
        el.setAttribute('aria-busy', 'true');
        el.dataset.skActive = 'true';
        el.innerHTML = html;
        return el;
    }

    /**
     * Clear loading state and optionally set real HTML with subtle fade-in
     */
    function clear(target, html) {
        const el = resolveEl(target);
        if (!el) return null;
        el.removeAttribute('aria-busy');
        delete el.dataset.skActive;
        if (typeof html === 'string') {
            el.innerHTML = html;
        }
        el.classList.remove('sk-fade-in');
        void el.offsetWidth;
        el.classList.add('sk-fade-in');
        return el;
    }

    /**
     * Put inline shimmer placeholders into ALL elements matching one or more CSS selectors
     * (ideal for top bar + sidebar user names, roles, and headers).
     */
    function setElementsLoading(selectors, isLoading, width = '110px', height = '0.95em') {
        const list = Array.isArray(selectors) ? selectors : [selectors];
        list.forEach((sel) => {
            if (!sel) return;
            const nodes = typeof sel === 'string'
                ? document.querySelectorAll(sel)
                : (sel instanceof Element ? [sel] : []);
            nodes.forEach((el) => {
                if (isLoading) {
                    el.setAttribute('aria-busy', 'true');
                    el.innerHTML = inline(width, height);
                } else {
                    el.removeAttribute('aria-busy');
                }
            });
        });
    }

    /**
     * Put inline shimmer placeholders into KPI stat elements (never show fake 0s while loading)
     */
    function setStatLoading(targets, isLoading, width = '60px') {
        const list = Array.isArray(targets) ? targets : [targets];
        list.forEach((t) => {
            const el = resolveEl(t);
            if (!el) return;
            if (isLoading) {
                el.setAttribute('aria-busy', 'true');
                el.innerHTML = inline(width, '1em');
            } else {
                el.removeAttribute('aria-busy');
            }
        });
    }

    /**
     * Overlay a matching chart skeleton on top of a chart's container without destroying the <canvas>
     */
    function setChartLoading(canvasOrContainer, isLoading, options = {}) {
        const el = resolveEl(canvasOrContainer);
        if (!el) return;
        const host = el.tagName === 'CANVAS' ? el.parentElement : el;
        if (!host) return;

        host.classList.add('sk-chart-host');
        let overlay = host.querySelector(':scope > .sk-chart-overlay');

        if (isLoading) {
            host.setAttribute('aria-busy', 'true');
            if (!overlay) {
                overlay = document.createElement('div');
                overlay.className = 'sk-chart-overlay';
                overlay.setAttribute('aria-hidden', 'true');
                overlay.innerHTML = chartHtml(options.type || 'bar');
                host.appendChild(overlay);
            }
        } else {
            host.removeAttribute('aria-busy');
            if (overlay) {
                overlay.remove();
            }
        }
    }

    /**
     * Subtle refreshing indicator that preserves existing visible content
     */
    function setRefreshing(target, isRefreshing) {
        const el = resolveEl(target);
        if (!el) return;
        if (isRefreshing) {
            el.classList.add('sk-refreshing');
            el.setAttribute('aria-busy', 'true');
        } else {
            el.classList.remove('sk-refreshing');
            el.removeAttribute('aria-busy');
        }
    }

    /**
     * Render a clean error state with a Retry button (supports normal containers and <tbody>)
     */
    function showError(target, options = {}) {
        const el = resolveEl(target);
        if (!el) return null;

        const title = options.title || 'Unable to load data';
        const message = options.message || 'Something went wrong while fetching data. Please try again.';
        const retryLabel = options.retryLabel || 'Retry';
        const compact = options.compact === true;
        const onRetry = typeof options.onRetry === 'function' ? options.onRetry : null;
        const colspan = Number(options.colspan) || 1;

        el.removeAttribute('aria-busy');
        delete el.dataset.skActive;

        const btnHtml = onRetry
            ? `<button type="button" class="sk-retry-btn" data-sk-retry><i class="fas fa-rotate-right" aria-hidden="true"></i> ${escapeHtml(retryLabel)}</button>`
            : '';

        const inner = `<div class="sk-error-state${compact ? ' sk-error-compact' : ''}" role="alert">`
            + '<div class="sk-error-icon" aria-hidden="true"><i class="fas fa-triangle-exclamation"></i></div>'
            + '<div class="sk-error-copy">'
            + `<p class="sk-error-title">${escapeHtml(title)}</p>`
            + `<p class="sk-error-message">${escapeHtml(message)}</p>`
            + '</div>'
            + btnHtml
            + '</div>';

        if (el.tagName === 'TBODY') {
            el.innerHTML = `<tr><td colspan="${colspan}" style="padding:16px;">${inner}</td></tr>`;
        } else {
            el.innerHTML = inner;
        }

        if (onRetry) {
            const btn = el.querySelector('[data-sk-retry]');
            if (btn) {
                btn.addEventListener('click', () => {
                    onRetry();
                });
            }
        }

        return el;
    }

    global.SkeletonLoader = {
        inline,
        tableRows,
        cards,
        feedPosts,
        activityList,
        kpiCards,
        chartHtml,
        form,
        profile,
        responseDetail,
        calendarGrid,
        pagination,
        mount,
        clear,
        setElementsLoading,
        setStatLoading,
        setChartLoading,
        setRefreshing,
        showError
    };
})(window);
