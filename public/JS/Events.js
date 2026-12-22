class EventManager {
    constructor() {
        this.apiBaseUrl = window.EVENTS_API_BASE || '/events';
        this.currentFilter = 'all';
        this.onlyMyEvents = false;
        this.searchKeyword = '';
        this.eventsById = new Map();
        this.currentEditingId = null;
        this.calYear = new Date().getFullYear();
        this.calMonth = new Date().getMonth();
        this.selectedDateKey = null;
        this.calNavBound = false;
        this.loadedEvents = [];
        this.loadSeq = 0;
        this.hasLoadedOnce = false;
    }

    async parseApiResponse(response) {
        const contentType = response.headers.get('content-type') || '';
        if (contentType.includes('application/json')) {
            return response.json();
        }

        const rawText = await response.text();
        return {
            success: false,
            message: `Unexpected response from server (${response.status}).`,
            raw: rawText,
        };
    }

    async loadEvents() {
        const listEl = document.getElementById('eventsList');
        if (!listEl) return;

        const seq = ++this.loadSeq;
        const sk = window.SkeletonLoader;
        const calGrid = document.getElementById('staffCalendarGrid');
        const monthLbl = document.getElementById('staffCalMonthLabel');

        if (sk) {
            if (!this.hasLoadedOnce) {
                sk.mount(listEl, sk.cards(3, { variant: 'event' }));
                if (calGrid) sk.mount(calGrid, sk.calendarGrid(14));
                if (monthLbl) sk.setStatLoading(monthLbl, true, '150px');
            } else {
                sk.setRefreshing(listEl, true);
            }
        } else {
            listEl.innerHTML = this.createStateCard(
                'fa-calendar-days',
                'Loading events',
                'Please wait while we prepare the latest event schedule.',
                'loading'
            );
        }

        try {
            const params = new URLSearchParams();
            if (this.currentFilter && this.currentFilter !== 'all') {
                params.append('filter', this.currentFilter);
            }
            if (this.onlyMyEvents) {
                params.append('mine', '1');
            }
            if (this.searchKeyword) {
                params.append('search', this.searchKeyword);
            }

            const query = params.toString();
            const response = await fetch(`${this.apiBaseUrl}/list${query ? `?${query}` : ''}`);
            const result = await this.parseApiResponse(response);
            if (seq !== this.loadSeq) return;

            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Failed to fetch events.');
            }

            const events = Array.isArray(result.data) ? result.data : [];
            this.loadedEvents = events;
            this.hasLoadedOnce = true;
            window.__staffEventsList = events;
            if (result.current_user_id) {
                window.__staffCurrentUserId = Number(result.current_user_id);
            }
            this.eventsById = new Map(events.map((event) => [String(event.id), event]));

            if (sk) {
                sk.setRefreshing(listEl, false);
                if (monthLbl) sk.setStatLoading(monthLbl, false);
                listEl.removeAttribute('aria-busy');
            }

            if (document.getElementById('staffCalendarGrid')) {
                this.bindCalendarControls();
                this.renderCalendar();
                if (calGrid) {
                    calGrid.removeAttribute('aria-busy');
                    calGrid.classList.add('sk-fade-in');
                }
                return;
            }

            if (events.length === 0) {
                listEl.innerHTML = this.createStateCard(
                    'fa-calendar-xmark',
                    'No events found',
                    'Try a different filter or search term, or create a new event to get started.'
                );
                return;
            }

            listEl.innerHTML = `
                <div class="staff-cal-agenda-list">
                    ${events.map((event) => this.createEventCard(event)).join('')}
                </div>
            `;
            listEl.classList.add('sk-fade-in');
        } catch (error) {
            if (seq !== this.loadSeq) return;
            console.error('Error loading events:', error);
            if (sk) {
                sk.setRefreshing(listEl, false);
                if (monthLbl) sk.setStatLoading(monthLbl, false);
                sk.showError(listEl, {
                    title: 'Failed to load events',
                    message: 'Could not retrieve the event schedule. Please try again.',
                    onRetry: () => this.loadEvents()
                });
            } else {
                listEl.innerHTML = this.createStateCard(
                    'fa-circle-exclamation',
                    'Failed to load events',
                    'Please try again in a moment.',
                    'error'
                );
            }
        }
    }

    bindCalendarControls() {
        if (this.calNavBound) return;
        this.calNavBound = true;

        document.getElementById('staffCalPrevBtn')?.addEventListener('click', () => {
            this.calMonth -= 1;
            if (this.calMonth < 0) {
                this.calMonth = 11;
                this.calYear -= 1;
            }
            this.selectedDateKey = null;
            this.renderCalendar();
        });

        document.getElementById('staffCalNextBtn')?.addEventListener('click', () => {
            this.calMonth += 1;
            if (this.calMonth > 11) {
                this.calMonth = 0;
                this.calYear += 1;
            }
            this.selectedDateKey = null;
            this.renderCalendar();
        });

        document.getElementById('staffCalTodayBtn')?.addEventListener('click', () => {
            const now = new Date();
            this.calYear = now.getFullYear();
            this.calMonth = now.getMonth();
            this.selectedDateKey = null;
            this.renderCalendar();
        });

        document.getElementById('staffCalAgendaResetBtn')?.addEventListener('click', () => {
            this.selectedDateKey = null;
            this.renderCalendar();
        });
    }

    selectCalendarDay(dateKey) {
        this.selectedDateKey = dateKey;
        this.renderCalendar();
        document.getElementById('staffCalAgenda')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }

    getEventDateKey(ev) {
        const raw = String(ev?.date || ev?.datetime || '').trim();
        const m = raw.match(/^(\d{4})-(\d{2})-(\d{2})/);
        return m ? `${m[1]}-${m[2]}-${m[3]}` : '';
    }

    getEventTemporalClass(ev) {
        const st = String(ev?.status || '').toLowerCase();
        if (st === 'cancelled' || st.includes('cancel')) return 'is-cancelled';
        if (st === 'ongoing') return 'is-ongoing';
        if (st === 'completed' || st === 'past') return 'is-past';
        const iso = ev?.datetime || (ev?.date && ev?.time ? `${ev.date}T${ev.time}` : ev?.date);
        const d = iso ? new Date(iso) : null;
        if (d && !Number.isNaN(d.getTime()) && d.getTime() < Date.now()) return 'is-past';
        return 'is-upcoming';
    }

    renderCalendar() {
        const grid = document.getElementById('staffCalendarGrid');
        const monthLabel = document.getElementById('staffCalMonthLabel');
        const monthCount = document.getElementById('staffCalMonthCount');
        if (!grid) return;

        const year = this.calYear;
        const month = this.calMonth;
        const firstOfMonth = new Date(year, month, 1);
        const daysInMonth = new Date(year, month + 1, 0).getDate();
        const startWeekday = firstOfMonth.getDay();

        const today = new Date();
        const todayKey = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
        const monthPrefix = `${year}-${String(month + 1).padStart(2, '0')}-`;

        if (monthLabel) {
            monthLabel.textContent = firstOfMonth.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
        }

        const eventsByDate = {};
        const monthEvents = [];
        (this.loadedEvents || []).forEach((ev) => {
            const key = this.getEventDateKey(ev);
            if (!key) return;
            if (!eventsByDate[key]) eventsByDate[key] = [];
            eventsByDate[key].push(ev);
            if (key.startsWith(monthPrefix)) monthEvents.push(ev);
        });

        if (monthCount) {
            monthCount.textContent = `${monthEvents.length} event${monthEvents.length === 1 ? '' : 's'} this month`;
        }

        const cells = [];
        for (let i = 0; i < startWeekday; i += 1) {
            cells.push('<div class="staff-cal-cell is-outside" aria-hidden="true"></div>');
        }

        for (let day = 1; day <= daysInMonth; day += 1) {
            const dateKey = `${year}-${String(month + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
            const dayEvents = eventsByDate[dateKey] || [];
            const isToday = dateKey === todayKey;
            const isSelected = dateKey === this.selectedDateKey;
            const hasMultiple = dayEvents.length > 1;

            const pills = dayEvents.slice(0, 2).map((ev) => {
                const cls = this.getEventTemporalClass(ev);
                return `
                    <button type="button" class="staff-cal-event-pill ${cls}" onclick="event.stopPropagation(); openStaffEventDetailsModal('${this.escapeHtml(ev.id)}')" title="${this.escapeHtml(ev.name || 'Event')}">
                        <span class="staff-cal-event-dot"></span>
                        <span class="staff-cal-event-name">${this.escapeHtml(ev.name || 'Untitled Event')}</span>
                    </button>
                `;
            }).join('');

            const moreBtn = dayEvents.length > 2
                ? `<button type="button" class="staff-cal-more-btn" onclick="event.stopPropagation(); eventManager.selectCalendarDay('${dateKey}')">+${dayEvents.length - 2} more</button>`
                : '';

            const mobileDots = dayEvents.length > 0
                ? `<div class="staff-cal-mobile-dots">${dayEvents.slice(0, 3).map(() => '<span></span>').join('')}${dayEvents.length > 3 ? '<em>+</em>' : ''}</div>`
                : '';

            cells.push(`
                <div class="staff-cal-cell${isToday ? ' is-today' : ''}${isSelected ? ' is-selected' : ''}${dayEvents.length > 0 ? ' has-events' : ''}" onclick="eventManager.selectCalendarDay('${dateKey}')">
                    <div class="staff-cal-cell-head">
                        <span class="staff-cal-day-num">${day}</span>
                        ${hasMultiple ? `<span class="staff-cal-multi-badge" title="${dayEvents.length} events on this date">${dayEvents.length}</span>` : ''}
                    </div>
                    <div class="staff-cal-cell-events">${pills}${moreBtn}</div>
                    ${mobileDots}
                </div>
            `);
        }

        const remainder = (startWeekday + daysInMonth) % 7;
        if (remainder !== 0) {
            for (let i = 0; i < 7 - remainder; i += 1) {
                cells.push('<div class="staff-cal-cell is-outside" aria-hidden="true"></div>');
            }
        }

        grid.innerHTML = cells.join('');
        this.renderCalendarAgenda(eventsByDate, monthEvents);
    }

    renderCalendarAgenda(eventsByDate, monthEvents) {
        const listEl = document.getElementById('eventsList');
        const titleEl = document.getElementById('staffCalAgendaTitle');
        const resetBtn = document.getElementById('staffCalAgendaResetBtn');
        if (!listEl) return;

        let items = monthEvents;
        if (this.selectedDateKey) {
            const d = new Date(`${this.selectedDateKey}T00:00:00`);
            const label = !Number.isNaN(d.getTime())
                ? d.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
                : this.selectedDateKey;
            if (titleEl) titleEl.textContent = `Events on ${label}`;
            if (resetBtn) resetBtn.hidden = false;
            items = eventsByDate[this.selectedDateKey] || [];
        } else {
            const firstOfMonth = new Date(this.calYear, this.calMonth, 1);
            const mLabel = firstOfMonth.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
            if (titleEl) titleEl.textContent = `Events in ${mLabel}`;
            if (resetBtn) resetBtn.hidden = true;
        }

        if (items.length === 0) {
            listEl.innerHTML = this.createStateCard(
                'fa-calendar-xmark',
                this.selectedDateKey ? 'No events on this date' : 'No events in this month',
                'Click "+ Create Event" above to schedule a new alumni event.'
            );
            return;
        }

        listEl.innerHTML = `
            <div class="staff-cal-agenda-list">
                ${items.map((event) => this.createEventCard(event)).join('')}
            </div>
        `;
        if (window.TimeAgo && typeof window.TimeAgo.refreshAll === 'function') {
            window.TimeAgo.refreshAll(listEl);
        }
    }

    createEventCard(eventData) {
        const posterName = String(eventData.posted_by_name || eventData.organizer || 'USTP Alumni Office').trim() || 'USTP Alumni Office';
        const posterRole = String(eventData.posted_by_role || '').trim();
        const posterLabel = posterRole ? `${posterName} · ${posterRole}` : posterName;
        const safeId = this.escapeHtml(eventData.id);

        return `
            <article class="staff-agenda-item" role="button" tabindex="0" data-event-id="${safeId}"
                     onclick="openStaffEventDetailsModal('${safeId}')"
                     onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openStaffEventDetailsModal('${safeId}');}">
                <strong class="staff-agenda-name">${this.escapeHtml(eventData.name || 'Untitled Event')}</strong>
                <span class="staff-agenda-poster"><i class="fas fa-user-tie" aria-hidden="true"></i> ${this.escapeHtml(posterLabel)}</span>
            </article>
        `;
    }

    createStateCard(iconClass, title, message, modifier = '') {
        const modifierClass = modifier ? ` event-state-${modifier}` : '';
        return `
            <div class="event-state-card${modifierClass}">
                <i class="fas ${iconClass}"></i>
                <h4>${this.escapeHtml(title)}</h4>
                <p>${this.escapeHtml(message)}</p>
            </div>
        `;
    }

    async createEvent(eventData) {
        try {
            const formData = new FormData();
            formData.append('name', eventData.name);
            formData.append('date', eventData.date);
            formData.append('time', eventData.time);
            formData.append('time_end', eventData.time_end || '');
            formData.append('location', eventData.location);
            formData.append('status', eventData.status || 'Active');
            formData.append('short_description', eventData.short_description || '');

            const response = await fetch(`${this.apiBaseUrl}/create`, {
                method: 'POST',
                body: formData,
            });

            const result = await this.parseApiResponse(response);
            if (!response.ok || !result.success) {
                alert(result.message || 'Failed to create event.');
                return;
            }

            closeCreateEventModal();
            await this.loadEvents();
        } catch (error) {
            console.error('Error creating event:', error);
            alert('Failed to create event. Please try again.');
        }
    }

    async updateEvent(id, eventData) {
        try {
            const response = await fetch(`${this.apiBaseUrl}/update/${id}`, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(eventData),
            });

            const result = await this.parseApiResponse(response);
            if (!response.ok || !result.success) {
                alert(result.message || 'Failed to update event.');
                return;
            }

            this.resetEventFormState();
            closeCreateEventModal();
            await this.loadEvents();
        } catch (error) {
            console.error('Error updating event:', error);
            alert('Failed to update event. Please try again.');
        }
    }

    async toggleCancelEvent(id, shouldCancel) {
        const ev = this.eventsById.get(String(id));
        const eventTitle = ev?.name || `Event #${id}`;
        const ac = typeof ensureStaffActionConfirm === 'function' ? await ensureStaffActionConfirm() : window.ActionConfirm;

        if (ac) {
            const confirmed = await ac.medium(shouldCancel ? {
                title: 'Cancel Event?',
                message: 'Are you sure you want to mark this event as cancelled?',
                record: eventTitle,
                consequence: 'The event status will change to Cancelled across all portals until you restore it.',
                confirmText: 'Yes, Cancel Event',
                cancelText: 'Keep Event',
                icon: 'fa-ban',
            } : {
                title: 'Restore Event?',
                message: 'Are you sure you want to restore this cancelled event?',
                record: eventTitle,
                consequence: 'The event status will automatically resume based on its scheduled date and time.',
                confirmText: 'Yes, Restore Event',
                cancelText: 'Keep Cancelled',
                icon: 'fa-rotate-left',
            });
            if (!confirmed) return;
        }

        try {
            const response = await fetch(`${this.apiBaseUrl}/update/${id}`, {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ status: shouldCancel ? 'Cancelled' : 'auto' }),
            });
            const result = await this.parseApiResponse(response);
            if (!response.ok || !result.success) {
                alert(result.message || 'Unable to update event status.');
                return;
            }
            await this.loadEvents();
        } catch (error) {
            console.error('Error toggling cancel status:', error);
            alert('Failed to update event status. Please try again.');
        }
    }

    async deleteEvent(id) {
        const ev = this.eventsById.get(String(id));
        const eventTitle = ev?.name || `Event #${id}`;
        const ac = typeof ensureStaffActionConfirm === 'function' ? await ensureStaffActionConfirm() : window.ActionConfirm;

        if (ac) {
            const confirmed = await ac.high({
                title: 'Delete Event Permanently?',
                message: 'You are about to permanently delete this event from the schedule.',
                record: eventTitle,
                consequence: 'This action cannot be undone and the event will be removed for all users.',
                requiredPhrase: 'DELETE',
                confirmText: 'Delete Permanently',
                cancelText: 'Cancel',
                icon: 'fa-trash-alt',
            });
            if (!confirmed) return;
        }

        try {
            const response = await fetch(`${this.apiBaseUrl}/delete/${id}`, { method: 'DELETE' });
            const result = await this.parseApiResponse(response);
            if (!response.ok || !result.success) {
                alert(result.message || 'Failed to delete event.');
                return;
            }

            await this.loadEvents();
        } catch (error) {
            console.error('Error deleting event:', error);
            alert('Failed to delete event. Please try again.');
        }
    }

    openEditEventModal(id) {
        const eventData = this.eventsById.get(String(id));
        if (!eventData) {
            alert('Unable to load the selected event.');
            return;
        }

        this.currentEditingId = id;
        this.setEventFormValues(eventData);
        this.updateEventModalUi('Edit Event', 'Save Changes');
        openCreateEventModal();
    }

    setEventFormValues(eventData) {
        const nameInput = document.getElementById('eventName');
        const dateInput = document.getElementById('eventDate');
        const timeInput = document.getElementById('eventTime');
        const timeEndInput = document.getElementById('eventTimeEnd');
        const locationInput = document.getElementById('eventLocation');
        const descriptionInput = document.getElementById('eventDescription');

        if (nameInput) nameInput.value = eventData.name || '';
        if (dateInput) dateInput.value = eventData.date || '';
        if (timeInput) timeInput.value = String(eventData.time || '').slice(0, 5);
        if (timeEndInput) timeEndInput.value = String(eventData.time_end || '').slice(0, 5);
        if (locationInput) locationInput.value = eventData.location || '';
        if (descriptionInput) {
            descriptionInput.value = eventData.short_description || eventData.description || '';
            this.updateDescriptionCharCount();
        }
        this.updatePostingAsHint(eventData);
    }

    updateDescriptionCharCount() {
        const descriptionInput = document.getElementById('eventDescription');
        const counterEl = document.getElementById('eventDescCharCount');
        if (!descriptionInput || !counterEl) return;
        const len = descriptionInput.value.length;
        counterEl.textContent = `${len} / 2000`;
    }

    updatePostingAsHint(eventData = null) {
        const hintEl = document.getElementById('eventPostingAsBadge');
        if (!hintEl) return;
        const currentAdmin = (document.querySelector('.staff-name')?.textContent || '').trim() || 'Head Admin';
        if (this.currentEditingId !== null && eventData && eventData.posted_by_name) {
            const roleSuffix = eventData.posted_by_role ? ` · ${eventData.posted_by_role}` : '';
            hintEl.innerHTML = `<i class="fas fa-user-tie" aria-hidden="true"></i><span>Originally posted by <strong>${this.escapeHtml(eventData.posted_by_name + roleSuffix)}</strong></span>`;
        } else {
            hintEl.innerHTML = `<i class="fas fa-user-tie" aria-hidden="true"></i><span>Posting as <strong>${this.escapeHtml(currentAdmin)} · Head Admin</strong></span>`;
        }
    }

    clearEventForm() {
        this.setEventFormValues({
            name: '',
            date: '',
            time: '',
            time_end: '',
            location: '',
            status: 'Active',
            short_description: '',
        });
    }

    updateEventModalUi(title, submitLabel) {
        const titleEl = document.getElementById('eventModalTitle');
        const submitBtn = document.getElementById('eventModalSubmitBtn');

        if (titleEl) titleEl.textContent = title;
        if (submitBtn) submitBtn.textContent = submitLabel;
    }

    resetEventFormState() {
        this.currentEditingId = null;
        this.clearEventForm();
        this.updateEventModalUi('Create New Event', 'Create Event');
    }

    getStatusClass(status) {
        const normalized = String(status || '').toLowerCase();
        if (normalized === 'active') return 'status-active';
        if (normalized === 'past') return 'status-past';
        return 'status-upcoming';
    }

    getTemporalAccentClass(eventDate, status) {
        if (Number.isNaN(eventDate.getTime())) return 'event-neutral';

        const normalized = String(status || '').toLowerCase();
        if (normalized === 'past') return 'event-past';

        const hoursUntilEvent = (eventDate.getTime() - Date.now()) / (1000 * 60 * 60);
        if (hoursUntilEvent <= 48 && hoursUntilEvent >= 0) {
            return 'event-soon';
        }

        return 'event-upcoming';
    }

    getRelativeDateLabel(eventDate) {
        const today = new Date();
        today.setHours(0, 0, 0, 0);

        const compareDate = new Date(eventDate);
        compareDate.setHours(0, 0, 0, 0);

        const diffDays = Math.round((compareDate.getTime() - today.getTime()) / (1000 * 60 * 60 * 24));

        if (diffDays === 0) return 'Happening today';
        if (diffDays === 1) return 'Coming tomorrow';
        if (diffDays > 1) return `In ${diffDays} days`;
        if (diffDays === -1) return 'Held yesterday';
        return `${Math.abs(diffDays)} days ago`;
    }

    escapeHtml(value) {
        return String(value)
            .replaceAll('&', '&amp;')
            .replaceAll('<', '&lt;')
            .replaceAll('>', '&gt;')
            .replaceAll('"', '&quot;')
            .replaceAll("'", '&#039;');
    }
}

let eventManager;

window.openCreateEventModal = function openCreateEventModal() {
    const modal = document.getElementById('createEventModal');
    if (window.eventManager && window.eventManager.currentEditingId === null) {
        window.eventManager.clearEventForm();
        window.eventManager.updateEventModalUi('Create New Event', 'Create Event');
    }
    if (modal) modal.style.display = 'flex';
};

window.closeCreateEventModal = function closeCreateEventModal() {
    const modal = document.getElementById('createEventModal');
    if (modal) modal.style.display = 'none';
    if (window.eventManager) {
        window.eventManager.resetEventFormState();
    }
};

window.submitEventForm = function submitEventForm() {
    const eventData = {
        name: (document.getElementById('eventName')?.value || '').trim(),
        date: (document.getElementById('eventDate')?.value || '').trim(),
        time: (document.getElementById('eventTime')?.value || '').trim(),
        time_end: (document.getElementById('eventTimeEnd')?.value || '').trim(),
        location: (document.getElementById('eventLocation')?.value || '').trim(),
        short_description: (document.getElementById('eventDescription')?.value || '').trim(),
    };

    if (!eventData.name || !eventData.date || !eventData.time || !eventData.location) {
        alert('Please fill in all required fields.');
        return;
    }

    if (eventData.time_end && eventData.time_end <= eventData.time) {
        alert('End time must be later than start time.');
        return;
    }

    if (eventManager.currentEditingId !== null) {
        eventManager.updateEvent(eventManager.currentEditingId, eventData);
        return;
    }

    eventManager.createEvent(eventData);
};

document.addEventListener('DOMContentLoaded', () => {
    eventManager = new EventManager();
    window.eventManager = eventManager;

    const searchInput = document.getElementById('searchEvents');
    if (searchInput) {
        searchInput.addEventListener('input', () => {
            eventManager.searchKeyword = searchInput.value.trim();
            eventManager.loadEvents();
        });
    }

    const myEventsBtn = document.getElementById('btnMyEventsToggle');
    if (myEventsBtn) {
        myEventsBtn.addEventListener('click', () => {
            eventManager.onlyMyEvents = !eventManager.onlyMyEvents;
            myEventsBtn.classList.toggle('is-active', eventManager.onlyMyEvents);
            myEventsBtn.setAttribute('aria-pressed', String(eventManager.onlyMyEvents));
            eventManager.selectedDateKey = null;
            eventManager.loadEvents();
        });
    }

    const filterButtons = document.querySelectorAll('.filter-btn');
    filterButtons.forEach((button) => {
        button.addEventListener('click', () => {
            filterButtons.forEach((btn) => btn.classList.remove('active'));
            button.classList.add('active');
            eventManager.currentFilter = button.dataset.filter || 'all';
            eventManager.loadEvents();
        });
    });

    window.addEventListener('click', (evt) => {
        const modal = document.getElementById('createEventModal');
        if (evt.target === modal) {
            closeCreateEventModal();
        }
    });

    const descInput = document.getElementById('eventDescription');
    if (descInput) {
        descInput.addEventListener('input', () => eventManager.updateDescriptionCharCount());
    }

    if (window.EventDateTimePicker) {
        window.EventDateTimePicker.enhanceDateInput(document.getElementById('eventDate'));
        window.EventDateTimePicker.enhanceTimeInput(document.getElementById('eventTime'), {
            placeholder: 'Select start time',
            allowClear: false,
            defaultHour: 8,
            defaultAmPm: 'AM',
        });
        window.EventDateTimePicker.enhanceTimeInput(document.getElementById('eventTimeEnd'), {
            placeholder: 'Select end time (optional)',
            allowClear: true,
            defaultHour: 5,
            defaultAmPm: 'PM',
        });
    }

    eventManager.loadEvents();
});
