/**
 * USTP Alumni Tracer — Custom USTP Navy & Gold Date & Time Picker
 * - Replaces generic browser date & time inputs with custom USTP Navy & Gold popovers.
 * - Keeps underlying hidden inputs in YYYY-MM-DD and HH:MM (24h) format for seamless form integration.
 * - Includes an "Okay" button on both Date and Time pickers to commit selection and close.
 */
(function (global) {
    'use strict';

    if (global.EventDateTimePicker) return;

    const STYLE_ID = 'ustpEventDateTimePickerStyles';
    const MONTH_NAMES = [
        'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December',
    ];
    const WEEKDAYS = ['Su', 'Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa'];

    let activePopover = null;
    let activeTrigger = null;

    function injectStyles() {
        if (document.getElementById(STYLE_ID)) return;
        const style = document.createElement('style');
        style.id = STYLE_ID;
        style.textContent = `
            .ustp-tp-trigger {
                width: 100%;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                padding: 9px 12px;
                background: #ffffff;
                border: 1px solid #cbd5e1;
                border-radius: 9px;
                font-family: inherit;
                font-size: 13px;
                color: #0f172a;
                cursor: pointer;
                text-align: left;
                transition: border-color 0.15s ease, box-shadow 0.15s ease;
                margin-bottom: 14px;
            }
            .coord-form-field .ustp-tp-trigger {
                margin-bottom: 0;
            }
            .ustp-tp-trigger:hover {
                border-color: #94a3b8;
            }
            .ustp-tp-trigger.is-open,
            .ustp-tp-trigger:focus-visible {
                outline: none;
                border-color: #1b365d;
                box-shadow: 0 0 0 3px rgba(27, 54, 93, 0.14);
            }
            .ustp-tp-trigger-text.is-placeholder {
                color: #94a3b8;
                font-weight: 400;
            }
            .ustp-tp-trigger-text {
                font-weight: 600;
                color: #0f172a;
            }
            .ustp-tp-trigger-icon {
                color: #1b365d;
                font-size: 13.5px;
                flex-shrink: 0;
            }
            .ustp-tp-popover {
                position: fixed;
                z-index: 99999;
                width: 288px;
                background: #ffffff;
                border: 1px solid #cbd5e1;
                border-radius: 14px;
                box-shadow: 0 20px 50px rgba(15, 23, 42, 0.24);
                overflow: hidden;
                font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
                animation: ustpTpFadeIn 0.14s ease-out;
            }
            .ustp-dp-popover {
                width: 304px;
            }
            @keyframes ustpTpFadeIn {
                from { opacity: 0; transform: translateY(-4px); }
                to { opacity: 1; transform: translateY(0); }
            }
            .ustp-tp-head {
                background: linear-gradient(135deg, #0c1f3d 0%, #1b365d 100%);
                color: #ffffff;
                padding: 12px 14px;
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
            }
            .ustp-tp-head-label {
                font-size: 10.5px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.08em;
                color: #f4b41a;
            }
            .ustp-tp-preview {
                font-size: 17px;
                font-weight: 800;
                letter-spacing: 0.01em;
                color: #ffffff;
                white-space: nowrap;
            }
            /* Date Picker Body */
            .ustp-dp-nav {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 6px;
                padding: 10px 12px 8px;
                background: #f8fafc;
                border-bottom: 1px solid #e2e8f0;
            }
            .ustp-dp-nav-btn {
                width: 28px;
                height: 28px;
                border-radius: 7px;
                border: 1px solid #cbd5e1;
                background: #ffffff;
                color: #1b365d;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 11px;
                cursor: pointer;
                flex-shrink: 0;
            }
            .ustp-dp-nav-btn:hover {
                background: #eff6ff;
                border-color: #1b365d;
            }
            .ustp-dp-selects {
                display: flex;
                align-items: center;
                gap: 5px;
                flex: 1;
                justify-content: center;
            }
            .ustp-dp-select {
                padding: 4px 6px;
                border: 1px solid #cbd5e1;
                border-radius: 7px;
                background: #ffffff;
                color: #0f172a;
                font-family: inherit;
                font-size: 12px;
                font-weight: 700;
                cursor: pointer;
                outline: none;
            }
            .ustp-dp-select:focus {
                border-color: #1b365d;
            }
            .ustp-dp-weekdays {
                display: grid;
                grid-template-columns: repeat(7, 1fr);
                padding: 8px 10px 4px;
                text-align: center;
            }
            .ustp-dp-weekdays span {
                font-size: 10.5px;
                font-weight: 800;
                color: #64748b;
                text-transform: uppercase;
            }
            .ustp-dp-grid {
                display: grid;
                grid-template-columns: repeat(7, 1fr);
                gap: 3px;
                padding: 2px 10px 10px;
            }
            .ustp-dp-day {
                height: 34px;
                border: 1px solid transparent;
                border-radius: 8px;
                background: transparent;
                color: #0f172a;
                font-family: inherit;
                font-size: 12.5px;
                font-weight: 600;
                cursor: pointer;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                transition: background 0.12s ease, color 0.12s ease, border-color 0.12s ease;
            }
            .ustp-dp-day:hover {
                background: #eff6ff;
                color: #1b365d;
            }
            .ustp-dp-day.is-empty {
                pointer-events: none;
            }
            .ustp-dp-day.is-today {
                border-color: #f4b41a;
                background: #fffbeb;
                color: #92400e;
                font-weight: 800;
            }
            .ustp-dp-day.is-selected {
                background: #1b365d !important;
                border-color: #1b365d !important;
                color: #ffffff !important;
                font-weight: 800;
                box-shadow: 0 3px 8px rgba(27, 54, 93, 0.24);
            }
            /* Time Picker Body */
            .ustp-tp-presets {
                display: flex;
                flex-wrap: wrap;
                gap: 5px;
                padding: 9px 12px;
                background: #f8fafc;
                border-bottom: 1px solid #e2e8f0;
            }
            .ustp-tp-preset {
                border: 1px solid #cbd5e1;
                background: #ffffff;
                color: #334155;
                font-family: inherit;
                font-size: 11px;
                font-weight: 700;
                padding: 4px 8px;
                border-radius: 999px;
                cursor: pointer;
                transition: all 0.12s ease;
            }
            .ustp-tp-preset:hover {
                border-color: #1b365d;
                color: #1b365d;
                background: #eff6ff;
            }
            .ustp-tp-cols {
                display: grid;
                grid-template-columns: 1fr 1fr 0.85fr;
                gap: 6px;
                padding: 10px 12px;
            }
            .ustp-tp-col-title {
                font-size: 10px;
                font-weight: 800;
                text-transform: uppercase;
                letter-spacing: 0.06em;
                color: #64748b;
                text-align: center;
                margin-bottom: 5px;
            }
            .ustp-tp-list {
                max-height: 156px;
                overflow-y: auto;
                display: flex;
                flex-direction: column;
                gap: 3px;
                padding-right: 2px;
            }
            .ustp-tp-list::-webkit-scrollbar {
                width: 4px;
            }
            .ustp-tp-list::-webkit-scrollbar-thumb {
                background: #cbd5e1;
                border-radius: 999px;
            }
            .ustp-tp-opt {
                border: none;
                background: transparent;
                color: #1e293b;
                font-family: inherit;
                font-size: 13px;
                font-weight: 600;
                padding: 6px 4px;
                border-radius: 7px;
                cursor: pointer;
                text-align: center;
                transition: background 0.12s ease, color 0.12s ease;
            }
            .ustp-tp-opt:hover {
                background: #eff6ff;
                color: #1b365d;
            }
            .ustp-tp-opt.is-selected {
                background: #1b365d;
                color: #ffffff;
                font-weight: 800;
            }
            .ustp-tp-ampm-opt {
                padding: 9px 4px;
                border: 1px solid #e2e8f0;
                background: #f8fafc;
            }
            .ustp-tp-ampm-opt.is-selected {
                background: #f4b41a;
                border-color: #e09f0b;
                color: #0f172a;
            }
            .ustp-tp-foot {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 8px;
                padding: 10px 12px;
                background: #f8fafc;
                border-top: 1px solid #e2e8f0;
            }
            .ustp-tp-clear {
                border: 1px solid #cbd5e1;
                background: #ffffff;
                color: #475569;
                font-family: inherit;
                font-size: 12px;
                font-weight: 700;
                padding: 7px 12px;
                border-radius: 8px;
                cursor: pointer;
            }
            .ustp-tp-clear:hover {
                background: #f1f5f9;
                color: #0f172a;
            }
            .ustp-tp-okay {
                border: none;
                background: linear-gradient(135deg, #1b365d 0%, #102442 100%);
                color: #ffffff;
                font-family: inherit;
                font-size: 12.5px;
                font-weight: 800;
                padding: 7px 20px;
                border-radius: 8px;
                cursor: pointer;
                margin-left: auto;
                box-shadow: 0 4px 10px rgba(27, 54, 93, 0.22);
            }
            .ustp-tp-okay:hover {
                background: #0c1f3d;
            }
        `;
        document.head.appendChild(style);
    }

    function pad2(n) {
        return String(n).padStart(2, '0');
    }

    function parseDateKey(val) {
        const m = String(val || '').trim().match(/^(\d{4})-(\d{2})-(\d{2})/);
        if (!m) return null;
        return { y: Number(m[1]), m: Number(m[2]) - 1, d: Number(m[3]) };
    }

    function toDateKey(y, m, d) {
        return `${y}-${pad2(m + 1)}-${pad2(d)}`;
    }

    function formatDateNice(val) {
        const p = parseDateKey(val);
        if (!p) return '';
        const dt = new Date(p.y, p.m, p.d);
        if (Number.isNaN(dt.getTime())) return '';
        return dt.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });
    }

    function parse24(val) {
        const m = String(val || '').trim().match(/^(\d{1,2}):(\d{2})/);
        if (!m) return null;
        const h24 = Math.min(23, Math.max(0, parseInt(m[1], 10)));
        const min = Math.min(59, Math.max(0, parseInt(m[2], 10)));
        const ampm = h24 >= 12 ? 'PM' : 'AM';
        const h12 = h24 % 12 || 12;
        return { h12, min, ampm, h24 };
    }

    function to24(h12, min, ampm) {
        let h24 = Number(h12) % 12;
        if (ampm === 'PM') h24 += 12;
        return `${pad2(h24)}:${pad2(min)}`;
    }

    function format12(val) {
        const parsed = parse24(val);
        if (!parsed) return '';
        return `${parsed.h12}:${pad2(parsed.min)} ${parsed.ampm}`;
    }

    function positionPopover(pop, trigger) {
        const rect = trigger.getBoundingClientRect();
        const popW = pop.offsetWidth || 296;
        const popH = pop.offsetHeight || 340;
        let top = rect.bottom + 6;
        if (top + popH > window.innerHeight - 10) {
            top = Math.max(10, rect.top - popH - 6);
        }
        let left = rect.left;
        if (left + popW > window.innerWidth - 10) {
            left = Math.max(10, window.innerWidth - popW - 10);
        }
        pop.style.top = `${top}px`;
        pop.style.left = `${left}px`;
    }

    function closeActivePopover() {
        if (activePopover) {
            activePopover.remove();
            activePopover = null;
        }
        if (activeTrigger) {
            activeTrigger.classList.remove('is-open');
            activeTrigger.setAttribute('aria-expanded', 'false');
            activeTrigger = null;
        }
    }

    function interceptValueSync(input, syncFn) {
        const proto = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
        if (proto && proto.set && proto.get) {
            Object.defineProperty(input, 'value', {
                configurable: true,
                get() {
                    return proto.get.call(this);
                },
                set(v) {
                    proto.set.call(this, v);
                    syncFn();
                },
            });
        }
        if (input.form) {
            input.form.addEventListener('reset', () => {
                setTimeout(() => {
                    input.value = '';
                    syncFn();
                }, 0);
            });
        }
    }

    function enhanceDateInput(input, options = {}) {
        if (!input || input.dataset.ustpDateEnhanced === 'true') return;
        injectStyles();
        input.dataset.ustpDateEnhanced = 'true';

        const placeholder = options.placeholder || 'Select event date';
        input.removeAttribute('required');
        input.type = 'hidden';

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'ustp-tp-trigger';
        trigger.setAttribute('aria-haspopup', 'dialog');
        trigger.setAttribute('aria-expanded', 'false');
        trigger.innerHTML = `
            <span class="ustp-tp-trigger-text is-placeholder">${placeholder}</span>
            <i class="fas fa-calendar-days ustp-tp-trigger-icon" aria-hidden="true"></i>
        `;
        input.insertAdjacentElement('afterend', trigger);

        const textEl = trigger.querySelector('.ustp-tp-trigger-text');
        const syncTriggerText = () => {
            const formatted = formatDateNice(input.value);
            if (formatted) {
                textEl.textContent = formatted;
                textEl.classList.remove('is-placeholder');
            } else {
                textEl.textContent = placeholder;
                textEl.classList.add('is-placeholder');
            }
        };

        interceptValueSync(input, syncTriggerText);
        syncTriggerText();

        trigger.addEventListener('click', (evt) => {
            evt.stopPropagation();
            if (activeTrigger === trigger) {
                closeActivePopover();
                return;
            }
            closeActivePopover();
            openDatePopover(input, trigger, { syncTriggerText });
        });
    }

    function openDatePopover(input, trigger, cfg) {
        const now = new Date();
        const todayKey = toDateKey(now.getFullYear(), now.getMonth(), now.getDate());
        const parsed = parseDateKey(input.value);
        let viewY = parsed ? parsed.y : now.getFullYear();
        let viewM = parsed ? parsed.m : now.getMonth();
        let selectedKey = parsed ? toDateKey(parsed.y, parsed.m, parsed.d) : todayKey;

        const pop = document.createElement('div');
        pop.className = 'ustp-tp-popover ustp-dp-popover';
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-label', 'Select date');

        const baseYear = now.getFullYear();
        const years = [];
        for (let y = baseYear - 2; y <= baseYear + 6; y += 1) years.push(y);
        if (!years.includes(viewY)) {
            years.push(viewY);
            years.sort((a, b) => a - b);
        }

        pop.innerHTML = `
            <div class="ustp-tp-head">
                <span class="ustp-tp-head-label">Event Date</span>
                <span class="ustp-tp-preview" data-dp-preview>${formatDateNice(selectedKey)}</span>
            </div>
            <div class="ustp-dp-nav">
                <button type="button" class="ustp-dp-nav-btn" data-dp-prev aria-label="Previous month"><i class="fas fa-chevron-left"></i></button>
                <div class="ustp-dp-selects">
                    <select class="ustp-dp-select" data-dp-month aria-label="Month">
                        ${MONTH_NAMES.map((name, idx) => `<option value="${idx}">${name}</option>`).join('')}
                    </select>
                    <select class="ustp-dp-select" data-dp-year aria-label="Year">
                        ${years.map((y) => `<option value="${y}">${y}</option>`).join('')}
                    </select>
                </div>
                <button type="button" class="ustp-dp-nav-btn" data-dp-next aria-label="Next month"><i class="fas fa-chevron-right"></i></button>
            </div>
            <div class="ustp-dp-weekdays">${WEEKDAYS.map((w) => `<span>${w}</span>`).join('')}</div>
            <div class="ustp-dp-grid" data-dp-grid></div>
            <div class="ustp-tp-foot">
                <button type="button" class="ustp-tp-clear" data-dp-today>Today</button>
                <button type="button" class="ustp-tp-okay" data-dp-okay>Okay</button>
            </div>
        `;

        pop.addEventListener('click', (e) => e.stopPropagation());
        document.body.appendChild(pop);

        const previewEl = pop.querySelector('[data-dp-preview]');
        const monthSel = pop.querySelector('[data-dp-month]');
        const yearSel = pop.querySelector('[data-dp-year]');
        const gridEl = pop.querySelector('[data-dp-grid]');

        const commitAndClose = () => {
            input.value = selectedKey;
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            cfg.syncTriggerText();
            closeActivePopover();
        };

        const renderDays = () => {
            if (monthSel) monthSel.value = String(viewM);
            if (yearSel) yearSel.value = String(viewY);
            if (previewEl) previewEl.textContent = formatDateNice(selectedKey) || 'Select date';

            const firstDow = new Date(viewY, viewM, 1).getDay();
            const daysInMonth = new Date(viewY, viewM + 1, 0).getDate();
            let html = '';
            for (let i = 0; i < firstDow; i += 1) {
                html += '<span class="ustp-dp-day is-empty"></span>';
            }
            for (let day = 1; day <= daysInMonth; day += 1) {
                const dk = toDateKey(viewY, viewM, day);
                const cls = [
                    'ustp-dp-day',
                    dk === todayKey ? 'is-today' : '',
                    dk === selectedKey ? 'is-selected' : '',
                ].filter(Boolean).join(' ');
                html += `<button type="button" class="${cls}" data-dk="${dk}">${day}</button>`;
            }
            gridEl.innerHTML = html;

            gridEl.querySelectorAll('[data-dk]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    selectedKey = btn.dataset.dk;
                    renderDays();
                });
                btn.addEventListener('dblclick', () => {
                    selectedKey = btn.dataset.dk;
                    commitAndClose();
                });
            });
        };

        pop.querySelector('[data-dp-prev]')?.addEventListener('click', () => {
            viewM -= 1;
            if (viewM < 0) { viewM = 11; viewY -= 1; }
            renderDays();
        });
        pop.querySelector('[data-dp-next]')?.addEventListener('click', () => {
            viewM += 1;
            if (viewM > 11) { viewM = 0; viewY += 1; }
            renderDays();
        });
        monthSel?.addEventListener('change', () => {
            viewM = Number(monthSel.value);
            renderDays();
        });
        yearSel?.addEventListener('change', () => {
            viewY = Number(yearSel.value);
            renderDays();
        });
        pop.querySelector('[data-dp-today]')?.addEventListener('click', () => {
            viewY = now.getFullYear();
            viewM = now.getMonth();
            selectedKey = todayKey;
            renderDays();
        });
        pop.querySelector('[data-dp-okay]')?.addEventListener('click', commitAndClose);

        renderDays();
        positionPopover(pop, trigger);

        trigger.classList.add('is-open');
        trigger.setAttribute('aria-expanded', 'true');
        activePopover = pop;
        activeTrigger = trigger;
    }

    function enhanceTimeInput(input, options = {}) {
        if (!input || input.dataset.ustpTimeEnhanced === 'true') return;
        injectStyles();
        input.dataset.ustpTimeEnhanced = 'true';

        const placeholder = options.placeholder || 'Select time';
        const allowClear = options.allowClear !== false;
        const defaultHour = options.defaultHour || 8;
        const defaultAmPm = options.defaultAmPm || 'AM';

        input.removeAttribute('required');
        input.type = 'hidden';

        const trigger = document.createElement('button');
        trigger.type = 'button';
        trigger.className = 'ustp-tp-trigger';
        trigger.setAttribute('aria-haspopup', 'dialog');
        trigger.setAttribute('aria-expanded', 'false');
        trigger.innerHTML = `
            <span class="ustp-tp-trigger-text is-placeholder">${placeholder}</span>
            <i class="fas fa-clock ustp-tp-trigger-icon" aria-hidden="true"></i>
        `;
        input.insertAdjacentElement('afterend', trigger);

        const textEl = trigger.querySelector('.ustp-tp-trigger-text');
        const syncTriggerText = () => {
            const formatted = format12(input.value);
            if (formatted) {
                textEl.textContent = formatted;
                textEl.classList.remove('is-placeholder');
            } else {
                textEl.textContent = placeholder;
                textEl.classList.add('is-placeholder');
            }
        };

        interceptValueSync(input, syncTriggerText);
        syncTriggerText();

        trigger.addEventListener('click', (evt) => {
            evt.stopPropagation();
            if (activeTrigger === trigger) {
                closeActivePopover();
                return;
            }
            closeActivePopover();
            openTimePopover(input, trigger, { defaultHour, defaultAmPm, allowClear, syncTriggerText });
        });
    }

    function openTimePopover(input, trigger, cfg) {
        const parsed = parse24(input.value);
        let selH = parsed ? parsed.h12 : cfg.defaultHour;
        let selM = parsed ? parsed.min : 0;
        let selAP = parsed ? parsed.ampm : cfg.defaultAmPm;

        const pop = document.createElement('div');
        pop.className = 'ustp-tp-popover';
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-label', 'Select time');

        const hours = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12];
        const mins = [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55];
        if (!mins.includes(selM)) {
            mins.push(selM);
            mins.sort((a, b) => a - b);
        }

        const presets = [
            { label: '8:00 AM', h: 8, m: 0, ap: 'AM' },
            { label: '10:00 AM', h: 10, m: 0, ap: 'AM' },
            { label: '1:00 PM', h: 1, m: 0, ap: 'PM' },
            { label: '3:00 PM', h: 3, m: 0, ap: 'PM' },
            { label: '5:00 PM', h: 5, m: 0, ap: 'PM' },
        ];

        pop.innerHTML = `
            <div class="ustp-tp-head">
                <span class="ustp-tp-head-label">Select Time</span>
                <span class="ustp-tp-preview" data-tp-preview>${selH}:${pad2(selM)} ${selAP}</span>
            </div>
            <div class="ustp-tp-presets">
                ${presets.map((p) => `<button type="button" class="ustp-tp-preset" data-preset-h="${p.h}" data-preset-m="${p.m}" data-preset-ap="${p.ap}">${p.label}</button>`).join('')}
            </div>
            <div class="ustp-tp-cols">
                <div>
                    <div class="ustp-tp-col-title">Hour</div>
                    <div class="ustp-tp-list" data-tp-hours>
                        ${hours.map((h) => `<button type="button" class="ustp-tp-opt${h === selH ? ' is-selected' : ''}" data-h="${h}">${pad2(h)}</button>`).join('')}
                    </div>
                </div>
                <div>
                    <div class="ustp-tp-col-title">Min</div>
                    <div class="ustp-tp-list" data-tp-mins>
                        ${mins.map((m) => `<button type="button" class="ustp-tp-opt${m === selM ? ' is-selected' : ''}" data-m="${m}">${pad2(m)}</button>`).join('')}
                    </div>
                </div>
                <div>
                    <div class="ustp-tp-col-title">Period</div>
                    <div class="ustp-tp-list" data-tp-ampm>
                        <button type="button" class="ustp-tp-opt ustp-tp-ampm-opt${selAP === 'AM' ? ' is-selected' : ''}" data-ap="AM">AM</button>
                        <button type="button" class="ustp-tp-opt ustp-tp-ampm-opt${selAP === 'PM' ? ' is-selected' : ''}" data-ap="PM">PM</button>
                    </div>
                </div>
            </div>
            <div class="ustp-tp-foot">
                ${cfg.allowClear ? '<button type="button" class="ustp-tp-clear" data-tp-clear>Clear</button>' : '<span></span>'}
                <button type="button" class="ustp-tp-okay" data-tp-okay>Okay</button>
            </div>
        `;

        pop.addEventListener('click', (e) => e.stopPropagation());
        document.body.appendChild(pop);
        positionPopover(pop, trigger);

        const previewEl = pop.querySelector('[data-tp-preview]');
        const refreshSelection = () => {
            if (previewEl) previewEl.textContent = `${selH}:${pad2(selM)} ${selAP}`;
            pop.querySelectorAll('[data-h]').forEach((b) => b.classList.toggle('is-selected', Number(b.dataset.h) === selH));
            pop.querySelectorAll('[data-m]').forEach((b) => b.classList.toggle('is-selected', Number(b.dataset.m) === selM));
            pop.querySelectorAll('[data-ap]').forEach((b) => b.classList.toggle('is-selected', b.dataset.ap === selAP));
        };

        pop.querySelectorAll('[data-h]').forEach((btn) => {
            btn.addEventListener('click', () => {
                selH = Number(btn.dataset.h);
                refreshSelection();
            });
        });

        pop.querySelectorAll('[data-m]').forEach((btn) => {
            btn.addEventListener('click', () => {
                selM = Number(btn.dataset.m);
                refreshSelection();
            });
        });

        pop.querySelectorAll('[data-ap]').forEach((btn) => {
            btn.addEventListener('click', () => {
                selAP = btn.dataset.ap;
                refreshSelection();
            });
        });

        pop.querySelectorAll('[data-preset-h]').forEach((btn) => {
            btn.addEventListener('click', () => {
                selH = Number(btn.dataset.presetH);
                selM = Number(btn.dataset.presetM);
                selAP = btn.dataset.presetAp;
                refreshSelection();
            });
        });

        pop.querySelector('[data-tp-clear]')?.addEventListener('click', () => {
            input.value = '';
            input.dispatchEvent(new Event('change', { bubbles: true }));
            cfg.syncTriggerText();
            closeActivePopover();
        });

        pop.querySelector('[data-tp-okay]')?.addEventListener('click', () => {
            input.value = to24(selH, selM, selAP);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
            cfg.syncTriggerText();
            closeActivePopover();
        });

        pop.querySelector('[data-tp-hours] .is-selected')?.scrollIntoView({ block: 'nearest' });
        pop.querySelector('[data-tp-mins] .is-selected')?.scrollIntoView({ block: 'nearest' });

        trigger.classList.add('is-open');
        trigger.setAttribute('aria-expanded', 'true');
        activePopover = pop;
        activeTrigger = trigger;
    }

    document.addEventListener('click', () => closeActivePopover());
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeActivePopover();
    });
    window.addEventListener('resize', () => closeActivePopover());

    global.EventDateTimePicker = {
        enhanceDateInput,
        enhanceTimeInput,
        close: closeActivePopover,
    };
})(window);
