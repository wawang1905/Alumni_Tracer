// ── Coordinator Logout ──
function getCoordinatorLogoutUrl() {
    return new URL('../auth/logout', window.location.href).toString();
}

async function coordinatorLogout() {
    const ac = typeof ensureCoordinatorActionConfirm === 'function'
        ? await ensureCoordinatorActionConfirm()
        : null;
    const confirmed = ac
        ? await ac.medium({
            title: 'Confirm Logout',
            message: 'Are you sure you want to log out of your Coordinator account?',
            confirmText: 'Yes, Log Out',
            cancelText: 'Cancel',
            icon: 'fa-right-from-bracket'
        })
        : window.confirm('Are you sure you want to log out?');
    if (!confirmed) return;

    const btn = document.getElementById('coordinatorLogoutBtn');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i><span>Logging out…</span>';
    }
    try {
        const response = await fetch(getCoordinatorLogoutUrl(), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        });
        const data = await response.json().catch(() => ({}));
        if (window.AppCache) window.AppCache.clearAll();
        window.location.href = data.redirect || '../';
    } catch {
        if (window.AppCache) window.AppCache.clearAll();
        window.location.href = '../';
    }
}

document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('coordinatorLogoutBtn')?.addEventListener('click', coordinatorLogout);
});

// ── Coordinator Sidebar Collapse (mirrors Staff sidebar behavior) ──
function initCoordinatorSidebarCollapse() {
    const sidebar = document.querySelector('.coordinator-sidebar');
    const brandBlock = document.querySelector('.brand-block');
    if (!sidebar || !brandBlock) return;

    // Add title attributes to nav items for collapsed tooltips
    document.querySelectorAll('.nav-item').forEach((item) => {
        const label = item.querySelector('span');
        if (label && !item.title) {
            item.title = label.textContent.trim();
        }
    });

    const desktopQuery = window.matchMedia('(min-width: 981px)');

    const applyState = () => {
        const shouldCollapse = desktopQuery.matches && localStorage.getItem('coordinatorSidebarCollapsed') === 'true';
        document.documentElement.classList.toggle('coordinator-sidebar-collapsed', shouldCollapse);
        const btn = document.querySelector('.coordinator-sidebar-toggle');
        if (btn) {
            btn.setAttribute('aria-label', shouldCollapse ? 'Expand sidebar' : 'Collapse sidebar');
            btn.setAttribute('aria-expanded', String(!shouldCollapse));
        }
    };

    let toggleButton = brandBlock.querySelector('.coordinator-sidebar-toggle');
    if (!toggleButton) {
        toggleButton = document.createElement('button');
        toggleButton.type = 'button';
        toggleButton.className = 'coordinator-sidebar-toggle';
        toggleButton.setAttribute('aria-label', 'Collapse sidebar');
        toggleButton.setAttribute('aria-expanded', 'true');
        toggleButton.innerHTML = '<i class="fas fa-angle-left" aria-hidden="true"></i>';
        brandBlock.appendChild(toggleButton);
    }

    if (toggleButton.dataset.toggleBound === 'true') {
        applyState();
        requestAnimationFrame(() => requestAnimationFrame(() => {
            document.documentElement.classList.remove('coordinator-sidebar-preload');
        }));
        return;
    }
    toggleButton.dataset.toggleBound = 'true';

    toggleButton.addEventListener('click', () => {
        if (!desktopQuery.matches) return;
        document.documentElement.classList.remove('coordinator-sidebar-preload');
        const nextValue = !document.documentElement.classList.contains('coordinator-sidebar-collapsed');
        localStorage.setItem('coordinatorSidebarCollapsed', String(nextValue));
        applyState();
    });

    if (typeof desktopQuery.addEventListener === 'function') {
        desktopQuery.addEventListener('change', applyState);
    } else {
        desktopQuery.addListener(applyState);
    }

    applyState();

    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            document.documentElement.classList.remove('coordinator-sidebar-preload');
        });
    });
}

document.addEventListener('DOMContentLoaded', initCoordinatorSidebarCollapse);
document.addEventListener('DOMContentLoaded', () => {
    const navItems = document.querySelectorAll('.nav-item[data-section]');
    const sections = document.querySelectorAll('.workspace-section');

    navItems.forEach((item) => {
        item.addEventListener('click', () => {
            const target = item.dataset.section;

            navItems.forEach((navItem) => navItem.classList.remove('active'));
            sections.forEach((section) => section.classList.remove('active'));

            item.classList.add('active');
            document.getElementById(target)?.classList.add('active');
        });
    });

    void loadCoordinatorSessionProfile();
    void initializeCoordinatorSurveyResponses();
    void initializeCoordinatorResponseDetails();
});

async function loadCoordinatorSessionProfile() {
    const sk = window.SkeletonLoader;
    const cache = window.AppCache;
    const cachedProfile = cache ? cache.getPeekForRole('coordinator', 'profile') : null;

    const applyProfileUi = (data) => {
        const name = String(data.name || '').trim() || 'Coordinator';
        const college = String(data.college || '').trim();

        document.querySelectorAll('.sidebar-user-name').forEach((el) => {
            el.removeAttribute('aria-busy');
            el.textContent = name;
        });
        document.querySelectorAll('.sidebar-user-role').forEach((el) => {
            el.removeAttribute('aria-busy');
            el.textContent = college || 'Unassigned College';
            if (college) el.title = college;
        });

        const lockedDeptEl = document.getElementById('coordLockedDeptLabel');
        if (lockedDeptEl) {
            lockedDeptEl.removeAttribute('aria-busy');
            lockedDeptEl.textContent = college || 'Unassigned College';
        }

        const topbarTitleEl = document.getElementById('topbarTitle');
        const topbarCollegeEyebrow = document.getElementById('topbarCollegeEyebrow');
        if (topbarCollegeEyebrow) {
            topbarCollegeEyebrow.removeAttribute('aria-busy');
            topbarCollegeEyebrow.textContent = college ? `${college} · Assigned College` : 'Assigned College';
        }
        if (topbarTitleEl && document.getElementById('graduatesYearChart')) {
            topbarTitleEl.removeAttribute('aria-busy');
            if (college) topbarTitleEl.textContent = college;
        }

        const topbarDeptEl = document.getElementById('topbarDept');
        if (topbarDeptEl) {
            topbarDeptEl.removeAttribute('aria-busy');
            if (college) topbarDeptEl.textContent = college;
        }

        const topbarEyebrow = document.querySelector('.coordinator-main > .topbar .eyebrow');
        if (topbarEyebrow && college && !topbarEyebrow.id) {
            topbarEyebrow.textContent = college;
        }
    };

    if (cachedProfile) {
        applyProfileUi(cachedProfile);
    } else if (sk) {
        sk.setElementsLoading(['.sidebar-user-name'], true, '112px');
        sk.setElementsLoading(['.sidebar-user-role', '#coordLockedDeptLabel', '#topbarDept'], true, '130px', '0.85em');
        sk.setElementsLoading(['#topbarCollegeEyebrow'], true, '160px', '0.85em');
        if (document.getElementById('graduatesYearChart')) {
            sk.setElementsLoading(['#topbarTitle'], true, '200px', '1em');
        }
    }

    try {
        const res = await fetch(coordinatorApiUrl('coordinator/session'), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) return null;
        const data = await res.json();
        if (!data?.success) return null;

        if (cache) {
            cache.setScope({
                role: 'coordinator',
                userId: data.email || data.name || 'coordinator',
                campusId: 0,
                collegeId: data.college_id || 0
            });
            cache.set('profile', {
                name: data.name || 'Coordinator',
                college: data.college || '',
                college_id: data.college_id || 0,
                department: data.department || '',
                department_id: data.department_id || 0
            }, 10 * 60 * 1000);
        }

        applyProfileUi(data);
        return data;
    } catch {
        if (!cachedProfile) {
            document.querySelectorAll('.sidebar-user-name').forEach((el) => {
                el.removeAttribute('aria-busy');
                el.textContent = 'Coordinator';
            });
            document.querySelectorAll('.sidebar-user-role').forEach((el) => {
                el.removeAttribute('aria-busy');
                el.textContent = 'Assigned College';
            });
        }
        return null;
    }
}

let coordinatorSurveys = [];
let coordinatorResponses = [];
let coordinatorNonRespondents = [];
let coordinatorResponseView = 'responded';
let coordinatorSelectedSurvey = null;
let coordinatorResponsePage = 1;
const coordinatorResponsesPerPage = 7;

function responseInitials(name) {
    return String(name).split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]).join('').toUpperCase();
}

function coordinatorApiUrl(path) {
    return new URL(`../${String(path).replace(/^\/+/, '')}`, window.location.href).toString();
}

function escapeCoordinatorHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function formatCoordinatorDateTime(value) {
    const date = new Date(String(value || '').replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return String(value || 'Date unavailable');
    return new Intl.DateTimeFormat(undefined, {
        year: 'numeric', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit'
    }).format(date);
}

function formatCoordinatorDate(value) {
    if (!value) return '';
    const date = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';
    return new Intl.DateTimeFormat(undefined, { year: 'numeric', month: 'short', day: 'numeric' }).format(date);
}

function getCoordinatorResponseRate(response) {
    const suppliedRate = Number(response?.completionRate);
    return Number.isFinite(suppliedRate) ? Math.max(0, Math.min(100, Math.round(suppliedRate))) : 100;
}

function getCoordinatorResponseStatus(response) {
    return getCoordinatorResponseRate(response) >= 100 ? 'Completed' : 'In Progress';
}

async function fetchCoordinatorJson(path) {
    const response = await fetch(coordinatorApiUrl(path), {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json' },
    });
    let result = null;
    try {
        result = await response.json();
    } catch (error) {
        throw new Error('The server returned an invalid response.');
    }
    if (!response.ok || !result?.success) {
        throw new Error(result?.message || 'Unable to load survey data.');
    }
    return result;
}

async function initializeCoordinatorSurveyResponses() {
    const tbody = document.getElementById('responsesTableBody');
    if (!tbody) return;

    const surveySelect = document.getElementById('coordinatorSurveySelect');
    document.getElementById('coordinatorResponseSearch')?.addEventListener('input', () => {
        coordinatorResponsePage = 1;
        renderCoordinatorSurveyResponses();
    });
    document.getElementById('coordinatorDeptFilter')?.addEventListener('change', () => {
        coordinatorResponsePage = 1;
        renderCoordinatorSurveyResponses();
    });
    document.getElementById('coordinatorBatchFilter')?.addEventListener('change', () => {
        coordinatorResponsePage = 1;
        renderCoordinatorSurveyResponses();
    });
    document.getElementById('applyResponseFilters')?.addEventListener('click', () => {
        coordinatorResponsePage = 1;
        renderCoordinatorSurveyResponses();
    });
    document.getElementById('resetResponseFilters')?.addEventListener('click', resetCoordinatorResponseFilters);
    document.getElementById('exportResponsesButton')?.addEventListener('click', exportCoordinatorResponses);
    document.getElementById('coordinatorResponsePagination')?.addEventListener('click', (event) => {
        const button = event.target.closest('button[data-page]');
        if (!button) return;
        coordinatorResponsePage = Number(button.dataset.page) || 1;
        renderCoordinatorSurveyResponses();
    });
    surveySelect?.addEventListener('change', () => void loadCoordinatorSurveyResponses(Number(surveySelect.value)));

    document.querySelectorAll('.sr-view-tab[data-sr-view]').forEach((tabBtn) => {
        tabBtn.addEventListener('click', () => {
            switchCoordinatorResponseView(tabBtn.dataset.srView || 'responded');
        });
    });

    const bindStatCardSwitch = (cardId, view) => {
        const card = document.getElementById(cardId);
        if (!card) return;
        card.addEventListener('click', () => switchCoordinatorResponseView(view));
        card.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                switchCoordinatorResponseView(view);
            }
        });
    };
    bindStatCardSwitch('srStatRespondedCard', 'responded');
    bindStatCardSwitch('srStatNotRespondedCard', 'not_responded');

    if (window.SkeletonLoader) {
        window.SkeletonLoader.mount(tbody, window.SkeletonLoader.tableRows(8, 6, { avatarCol: 1, badgeCols: [4], actionCol: true }));
    }

    try {
        const result = await fetchCoordinatorJson('surveys/list');
        coordinatorSurveys = Array.isArray(result.data) ? result.data : [];
        if (coordinatorSurveys.length === 0) {
            surveySelect.innerHTML = '<option value="">No surveys available</option>';
            renderCoordinatorResponseState('No surveys available', 'Create and publish a survey before reviewing responses.');
            updateCoordinatorResponseStats([]);
            return;
        }

        surveySelect.innerHTML = coordinatorSurveys.map((survey) =>
            `<option value="${Number(survey.id)}">${escapeCoordinatorHtml(survey.title || `Survey ${survey.id}`)}</option>`
        ).join('');
        surveySelect.disabled = false;
        const requestedSurveyId = Number(new URLSearchParams(window.location.search).get('surveyId'));
        const initialSurvey = coordinatorSurveys.find((survey) => Number(survey.id) === requestedSurveyId) || coordinatorSurveys[0];
        surveySelect.value = String(initialSurvey.id);
        await loadCoordinatorSurveyResponses(Number(initialSurvey.id));
    } catch (error) {
        surveySelect.innerHTML = '<option value="">Unable to load surveys</option>';
        if (window.SkeletonLoader) {
            window.SkeletonLoader.showError(tbody, {
                colspan: 10,
                title: 'Unable to load survey responses',
                message: error.message || 'Could not load surveys from the server.',
                onRetry: initializeCoordinatorSurveyResponses
            });
        } else {
            renderCoordinatorResponseState('Unable to load responses', error.message);
        }
        updateCoordinatorResponseStats([]);
    }
}

async function loadCoordinatorSurveyResponses(surveyId) {
    const tbody = document.getElementById('responsesTableBody');
    if (!tbody || !surveyId) return;
    if (window.SkeletonLoader) {
        window.SkeletonLoader.mount(tbody, window.SkeletonLoader.tableRows(8, 6, { avatarCol: 1, badgeCols: [4], actionCol: true }));
    } else {
        tbody.innerHTML = '<tr><td colspan="8" class="coordinator-table-state">Loading survey responses…</td></tr>';
    }
    coordinatorSelectedSurvey = coordinatorSurveys.find((survey) => Number(survey.id) === Number(surveyId)) || null;
    coordinatorResponsePage = 1;

    try {
        const [result, nonRespResult] = await Promise.all([
            fetchCoordinatorJson(`surveys/${encodeURIComponent(surveyId)}/responses`),
            fetchCoordinatorJson(`coordinator/surveys/${encodeURIComponent(surveyId)}/non-respondents`).catch(() => ({ nonRespondents: [] })),
        ]);
        coordinatorSelectedSurvey = result.survey || coordinatorSelectedSurvey;
        coordinatorResponses = Array.isArray(result.responses) ? result.responses : [];
        coordinatorNonRespondents = Array.isArray(nonRespResult?.nonRespondents) ? nonRespResult.nonRespondents : [];
        populateCoordinatorResponseFilterOptions(coordinatorResponses, coordinatorNonRespondents);
        const url = new URL(window.location.href);
        url.searchParams.set('surveyId', String(surveyId));
        window.history.replaceState({}, '', url);
        renderCoordinatorSurveyResponses();
        tbody.removeAttribute('aria-busy');
        tbody.classList.add('sk-fade-in');
    } catch (error) {
        coordinatorResponses = [];
        coordinatorNonRespondents = [];
        populateCoordinatorResponseFilterOptions([], []);
        if (window.SkeletonLoader) {
            window.SkeletonLoader.showError(tbody, {
                colspan: 8,
                title: 'Unable to load responses',
                message: error.message || 'Could not retrieve survey responses.',
                onRetry: () => loadCoordinatorSurveyResponses(surveyId)
            });
        } else {
            renderCoordinatorResponseState('Unable to load responses', error.message);
        }
        updateCoordinatorResponseStats([], []);
    }
}

function switchCoordinatorResponseView(view) {
    const nextView = view === 'not_responded' ? 'not_responded' : 'responded';
    coordinatorResponseView = nextView;
    coordinatorResponsePage = 1;

    document.querySelectorAll('.sr-view-tab[data-sr-view]').forEach((btn) => {
        const isActive = btn.dataset.srView === nextView;
        btn.classList.toggle('is-active', isActive);
        btn.setAttribute('aria-selected', isActive ? 'true' : 'false');
    });

    renderCoordinatorSurveyResponses();
}
window.switchCoordinatorResponseView = switchCoordinatorResponseView;

function populateCoordinatorResponseFilterOptions(responses, nonRespondents = []) {
    const deptSelect = document.getElementById('coordinatorDeptFilter');
    const batchSelect = document.getElementById('coordinatorBatchFilter');
    const combined = [...(responses || []), ...(nonRespondents || [])];

    if (deptSelect) {
        const prevDept = deptSelect.value || 'all';
        const deptSet = new Set();
        combined.forEach((r) => {
            const d = String(r.course || r.department || '').trim();
            if (d) deptSet.add(d);
        });
        const sortedDepts = Array.from(deptSet).sort((a, b) => a.localeCompare(b));
        deptSelect.innerHTML = '<option value="all">All Departments</option>' +
            sortedDepts.map((d) => `<option value="${escapeCoordinatorHtml(d)}">${escapeCoordinatorHtml(d)}</option>`).join('');
        deptSelect.value = sortedDepts.includes(prevDept) ? prevDept : 'all';
    }

    if (batchSelect) {
        const prevBatch = batchSelect.value || 'all';
        const batchSet = new Set();
        combined.forEach((r) => {
            const yr = String(r.graduationYear || '').trim();
            if (yr) batchSet.add(yr);
        });
        const sortedBatches = Array.from(batchSet).sort((a, b) => Number(b) - Number(a) || b.localeCompare(a));
        batchSelect.innerHTML = '<option value="all">All Batches</option>' +
            sortedBatches.map((yr) => `<option value="${escapeCoordinatorHtml(yr)}">Batch ${escapeCoordinatorHtml(yr)}</option>`).join('');
        batchSelect.value = sortedBatches.includes(prevBatch) ? prevBatch : 'all';
    }
}

function getFilteredCoordinatorResponses() {
    const query = String(document.getElementById('coordinatorResponseSearch')?.value || '').trim().toLowerCase();
    const dept = String(document.getElementById('coordinatorDeptFilter')?.value || 'all').trim();
    const batch = String(document.getElementById('coordinatorBatchFilter')?.value || 'all').trim();

    return coordinatorResponses.filter((response) => {
        const searchable = [response.firstName, response.lastName, response.alumniName, response.userName, response.respondentEmail, response.alumniRecordId, response.college, response.course, response.graduationYear]
            .map((value) => String(value || '').toLowerCase()).join(' ');
        const respDept = String(response.course || response.department || '').trim();
        const respBatch = String(response.graduationYear || '').trim();
        return (!query || searchable.includes(query))
            && (dept === 'all' || respDept === dept)
            && (batch === 'all' || respBatch === batch);
    });
}

function getFilteredCoordinatorNonRespondents() {
    const query = String(document.getElementById('coordinatorResponseSearch')?.value || '').trim().toLowerCase();
    const dept = String(document.getElementById('coordinatorDeptFilter')?.value || 'all').trim();
    const batch = String(document.getElementById('coordinatorBatchFilter')?.value || 'all').trim();

    return coordinatorNonRespondents.filter((al) => {
        const searchable = [al.firstName, al.lastName, al.fullName, al.email, al.alumniRecordId, al.contactNumber, al.college, al.department, al.departmentAbbr, al.graduationYear]
            .map((value) => String(value || '').toLowerCase()).join(' ');
        const alDept = String(al.course || al.department || '').trim();
        const alBatch = String(al.graduationYear || '').trim();
        return (!query || searchable.includes(query))
            && (dept === 'all' || alDept === dept)
            && (batch === 'all' || alBatch === batch);
    });
}

function renderCoordinatorSurveyResponses() {
    const tbody = document.getElementById('responsesTableBody');
    const thead = document.getElementById('responsesTableHead');
    if (!tbody) return;

    const filteredResponded = getFilteredCoordinatorResponses();
    const filteredNotResponded = getFilteredCoordinatorNonRespondents();
    updateCoordinatorResponseStats(filteredResponded, filteredNotResponded);

    const tabRespEl = document.getElementById('srTabRespondedCount');
    const tabNotRespEl = document.getElementById('srTabNotRespondedCount');
    if (tabRespEl) tabRespEl.textContent = String(filteredResponded.length);
    if (tabNotRespEl) tabNotRespEl.textContent = String(filteredNotResponded.length);

    const isNotRespondedView = coordinatorResponseView === 'not_responded';
    const headingEl = document.getElementById('srTableTitleHeading');
    const iconEl = document.getElementById('srTableTitleIcon');
    if (headingEl) {
        headingEl.textContent = isNotRespondedView ? 'Not Responded Alumni' : 'Submitted Responses';
    }
    if (iconEl) {
        iconEl.innerHTML = isNotRespondedView
            ? '<i class="fas fa-user-clock" aria-hidden="true"></i>'
            : '<i class="fas fa-clipboard-check" aria-hidden="true"></i>';
    }

    const activeList = isNotRespondedView ? filteredNotResponded : filteredResponded;
    const colSpan = isNotRespondedView ? 7 : 8;

    if (thead) {
        thead.innerHTML = isNotRespondedView
            ? `
                <tr>
                    <th>#</th>
                    <th>Alumnus</th>
                    <th>Alumni ID</th>
                    <th>Department</th>
                    <th>Batch</th>
                    <th>Contact</th>
                    <th>Status</th>
                </tr>
            `
            : `
                <tr>
                    <th>#</th>
                    <th>Respondent</th>
                    <th>Department</th>
                    <th>Batch</th>
                    <th>Status</th>
                    <th>Submitted At</th>
                    <th>Completion</th>
                    <th>Action</th>
                </tr>
            `;
    }

    const visibleBadge = document.getElementById('srVisibleBadge');
    if (visibleBadge) {
        visibleBadge.textContent = `${activeList.length} ${activeList.length === 1 ? 'entry' : 'entries'}`;
    }

    if (activeList.length === 0) {
        if (isNotRespondedView) {
            const hasAny = coordinatorNonRespondents.length > 0;
            renderCoordinatorResponseState(
                hasAny ? 'No matching non-respondents' : 'Everyone has responded!',
                hasAny
                    ? 'Try changing or clearing your department, batch, or search filters.'
                    : 'All alumni in your college have already answered this survey.',
                colSpan
            );
        } else {
            const hasResponses = coordinatorResponses.length > 0;
            renderCoordinatorResponseState(
                hasResponses ? 'No matching responses' : 'No responses yet',
                hasResponses ? 'Try changing or resetting the filters.' : 'Submitted alumni responses for this survey will appear here.',
                colSpan
            );
        }
        return;
    }

    const totalPages = Math.max(1, Math.ceil(activeList.length / coordinatorResponsesPerPage));
    coordinatorResponsePage = Math.min(coordinatorResponsePage, totalPages);
    const startIndex = (coordinatorResponsePage - 1) * coordinatorResponsesPerPage;
    const visible = activeList.slice(startIndex, startIndex + coordinatorResponsesPerPage);

    if (isNotRespondedView) {
        tbody.innerHTML = visible.map((al, index) => {
            const name = al.fullName || `${al.firstName || ''} ${al.lastName || ''}`.trim() || 'Alumni';
            const email = al.email || 'Email unavailable';
            const alumniId = al.alumniRecordId || '—';
            const dept = String(al.department || al.course || '').trim() || '—';
            const batch = String(al.graduationYear || '').trim() || '—';
            const contact = String(al.contactNumber || '').trim() || '—';
            return `
                <tr>
                    <td class="sr-idx-cell">${startIndex + index + 1}</td>
                    <td>
                        <div class="sr-respondent-cell">
                            <span class="sr-avatar is-not-responded">${escapeCoordinatorHtml(responseInitials(name) || 'AL')}</span>
                            <div class="sr-respondent-copy">
                                <strong>${escapeCoordinatorHtml(name)}</strong>
                                <small>${escapeCoordinatorHtml(email)}</small>
                            </div>
                        </div>
                    </td>
                    <td><code style="font-size:12px;">${escapeCoordinatorHtml(alumniId)}</code></td>
                    <td><span class="sr-dept-pill">${escapeCoordinatorHtml(dept)}</span></td>
                    <td><span class="sr-batch-text">${escapeCoordinatorHtml(batch)}</span></td>
                    <td><span class="sr-contact-text">${escapeCoordinatorHtml(contact)}</span></td>
                    <td><span class="response-badge not-responded">Not Responded</span></td>
                </tr>
            `;
        }).join('');
    } else {
        tbody.innerHTML = visible.map((response, index) => {
            const name = response.alumniName || response.userName || `${response.firstName || ''} ${response.lastName || ''}`.trim() || 'Alumni respondent';
            const email = response.respondentEmail || 'Email unavailable';
            const dept = String(response.course || response.department || '').trim() || '—';
            const batch = String(response.graduationYear || '').trim() || '—';
            const status = getCoordinatorResponseStatus(response);
            const rate = getCoordinatorResponseRate(response);
            const statusClass = status === 'Completed' ? 'completed' : 'progress';
            return `
                <tr>
                    <td class="sr-idx-cell">${startIndex + index + 1}</td>
                    <td>
                        <div class="sr-respondent-cell">
                            <span class="sr-avatar">${escapeCoordinatorHtml(responseInitials(name) || 'AL')}</span>
                            <div class="sr-respondent-copy">
                                <strong>${escapeCoordinatorHtml(name)}</strong>
                                <small>${escapeCoordinatorHtml(email)}</small>
                            </div>
                        </div>
                    </td>
                    <td><span class="sr-dept-pill">${escapeCoordinatorHtml(dept)}</span></td>
                    <td><span class="sr-batch-text">${escapeCoordinatorHtml(batch)}</span></td>
                    <td><span class="response-badge ${statusClass}">${escapeCoordinatorHtml(status)}</span></td>
                    <td class="sr-date-cell">${escapeCoordinatorHtml(formatCoordinatorDateTime(response.submittedAt))}</td>
                    <td><div class="rate-cell"><span><i style="width:${rate}%"></i></span>${rate}%</div></td>
                    <td><a class="view-btn sr-view-btn" href="SurveyResponseDetails.html?responseId=${Number(response.id)}&surveyId=${Number(coordinatorSelectedSurvey?.id || response.surveyId)}"><i class="far fa-eye"></i> View</a></td>
                </tr>
            `;
        }).join('');
    }

    renderCoordinatorPagination(activeList.length, startIndex, visible.length);
}

function renderCoordinatorResponseState(title, message, colSpan = 8) {
    const tbody = document.getElementById('responsesTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="${colSpan}" class="coordinator-table-state"><strong>${escapeCoordinatorHtml(title)}</strong><span>${escapeCoordinatorHtml(message)}</span></td></tr>`;
    }
    const count = document.getElementById('coordinatorResponseCount');
    if (count) count.textContent = 'Showing 0 entries';
    const pagination = document.getElementById('coordinatorResponsePagination');
    if (pagination) pagination.innerHTML = '';
}

function renderCoordinatorPagination(total, startIndex, visibleCount) {
    const count = document.getElementById('coordinatorResponseCount');
    if (count) count.textContent = `Showing ${startIndex + 1} to ${startIndex + visibleCount} of ${total} entries`;
    const pagination = document.getElementById('coordinatorResponsePagination');
    if (!pagination) return;
    const totalPages = Math.ceil(total / coordinatorResponsesPerPage);
    const pages = [];
    for (let page = 1; page <= totalPages; page += 1) {
        if (page === 1 || page === totalPages || Math.abs(page - coordinatorResponsePage) <= 1) pages.push(page);
    }
    let previous = 0;
    const pageButtons = pages.map((page) => {
        const gap = previous && page - previous > 1 ? '<span aria-hidden="true">…</span>' : '';
        previous = page;
        return `${gap}<button type="button" data-page="${page}" class="${page === coordinatorResponsePage ? 'active' : ''}" aria-current="${page === coordinatorResponsePage ? 'page' : 'false'}">${page}</button>`;
    }).join('');
    pagination.innerHTML = `<button type="button" data-page="${coordinatorResponsePage - 1}" aria-label="Previous page" title="Previous page" ${coordinatorResponsePage === 1 ? 'disabled' : ''}><i class="fas fa-chevron-left" aria-hidden="true"></i></button>${pageButtons}<button type="button" data-page="${coordinatorResponsePage + 1}" aria-label="Next page" title="Next page" ${coordinatorResponsePage === totalPages ? 'disabled' : ''}><i class="fas fa-chevron-right" aria-hidden="true"></i></button>`;
}

function updateCoordinatorResponseStats(responses, nonRespondents = []) {
    const total = responses.length;
    const notResponded = nonRespondents.length;
    const collegeScopeTotal = total + notResponded;
    const complete = responses.filter((response) => getCoordinatorResponseStatus(response) === 'Completed').length;
    const progress = total - complete;
    const average = total ? Math.round(responses.reduce((sum, response) => sum + getCoordinatorResponseRate(response), 0) / total) : 0;
    const setText = (id, value) => { const element = document.getElementById(id); if (element) element.textContent = value; };
    setText('totalResponsesStat', String(total));
    setText('completeResponsesStat', String(complete));
    setText('progressResponsesStat', String(progress));
    setText('completeResponsesRate', `${total ? Math.round((complete / total) * 100) : 0}%`);
    setText('progressResponsesRate', `${total ? Math.round((progress / total) * 100) : 0}%`);
    setText('averageCompletionStat', `${average}%`);
    setText('notRespondedStat', String(notResponded));
    setText('notRespondedRate', `${collegeScopeTotal ? Math.round((notResponded / collegeScopeTotal) * 100) : 0}%`);
}

function resetCoordinatorResponseFilters() {
    const searchEl = document.getElementById('coordinatorResponseSearch');
    if (searchEl) searchEl.value = '';
    const dept = document.getElementById('coordinatorDeptFilter');
    if (dept) dept.value = 'all';
    const batch = document.getElementById('coordinatorBatchFilter');
    if (batch) batch.value = 'all';
    coordinatorResponsePage = 1;
    renderCoordinatorSurveyResponses();
}

function neutralizeCsvFormula(value) {
    const str = String(value ?? '');
    if (str !== '' && (/^[\t\r\n]*[=+\-@]/.test(str) || /^[\t\r\n]/.test(str))) {
        return `'${str}`;
    }
    return str;
}

function downloadCoordinatorCsv(filename, rows) {
    const csv = rows.map((row) => row.map((value) => `"${neutralizeCsvFormula(value).replace(/"/g, '""')}"`).join(',')).join('\r\n');
    const url = URL.createObjectURL(new Blob([`\uFEFF${csv}`], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
}

let __coordinatorAllBatches = [];

async function ensureCoordinatorBatchesLoaded() {
    if (__coordinatorAllBatches.length > 0) return __coordinatorAllBatches;
    try {
        const res = await fetch(coordinatorApiUrl('coordinator/session'), {
            credentials: 'same-origin',
            cache: 'no-store',
        });
        const data = await res.json().catch(() => ({}));
        if (res.ok && data.success && Array.isArray(data.batches)) {
            __coordinatorAllBatches = data.batches.map((b) => String(b).trim()).filter(Boolean);
        }
    } catch (_) {}

    // Merge any batches present in currently loaded responses as fallback
    const merged = new Set(__coordinatorAllBatches);
    (coordinatorResponses || []).forEach((r) => {
        const yr = String(r.graduationYear || '').trim();
        if (yr) merged.add(yr);
    });
    __coordinatorAllBatches = Array.from(merged).sort((a, b) => Number(b) - Number(a) || b.localeCompare(a));
    return __coordinatorAllBatches;
}

function showCoordinatorExportError(msg) {
    const el = document.getElementById('srExportModalError');
    if (!el) return;
    if (!msg) {
        el.hidden = true;
        el.textContent = '';
    } else {
        el.textContent = msg;
        el.hidden = false;
    }
}

async function exportCoordinatorResponses() {
    const modal = document.getElementById('srExportBatchModal');
    const selectEl = document.getElementById('srExportBatchSelect');
    const hintEl = document.getElementById('srExportScopeHint');
    if (!modal || !selectEl) return;

    showCoordinatorExportError('');
    selectEl.innerHTML = '<option value="">Loading batches…</option>';
    modal.hidden = false;

    const batches = await ensureCoordinatorBatchesLoaded();
    if (batches.length === 0) {
        selectEl.innerHTML = '<option value="">No alumni batches found in your college</option>';
    } else {
        const activeFilterBatch = String(document.getElementById('coordinatorBatchFilter')?.value || 'all').trim();
        selectEl.innerHTML = '<option value="">— Choose a Graduation Batch —</option>' +
            batches.map((yr) => `<option value="${escapeCoordinatorHtml(yr)}">Batch ${escapeCoordinatorHtml(yr)}</option>`).join('');
        if (activeFilterBatch !== '' && activeFilterBatch !== 'all' && batches.includes(activeFilterBatch)) {
            selectEl.value = activeFilterBatch;
        }
    }

    // Wire format radio cards once
    modal.querySelectorAll('input[name="srExportFormat"]').forEach((radio) => {
        if (radio.dataset.bound === 'true') return;
        radio.dataset.bound = 'true';
        radio.addEventListener('change', () => {
            modal.querySelectorAll('[data-format-card]').forEach((card) => {
                card.classList.toggle('is-selected', card.dataset.formatCard === radio.value);
            });
        });
    });

    if (hintEl) {
        const surveyName = String(coordinatorSelectedSurvey?.title || 'Selected Survey');
        const deptSel = document.getElementById('coordinatorDeptFilter');
        const deptLabel = deptSel && deptSel.value !== 'all' ? deptSel.value : 'All Departments in College';
        hintEl.innerHTML = `<i class="fas fa-circle-info" aria-hidden="true"></i><span><strong>Survey:</strong> ${escapeCoordinatorHtml(surveyName)} &nbsp;·&nbsp; <strong>Scope:</strong> ${escapeCoordinatorHtml(deptLabel)}</span>`;
    }
}

function closeCoordinatorExportModal() {
    const modal = document.getElementById('srExportBatchModal');
    if (modal) modal.hidden = true;
    showCoordinatorExportError('');
}
window.closeCoordinatorExportModal = closeCoordinatorExportModal;

async function confirmCoordinatorBatchExport() {
    showCoordinatorExportError('');
    const selectEl = document.getElementById('srExportBatchSelect');
    const batch = String(selectEl?.value || '').trim();
    if (!batch) {
        showCoordinatorExportError('Please select a graduation batch to export.');
        selectEl?.focus();
        return;
    }

    const format = String(document.querySelector('input[name="srExportFormat"]:checked')?.value || 'xlsx').trim().toLowerCase();
    const isPdf = format === 'pdf';

    const btn = document.getElementById('srExportConfirmBtn');
    const prevHtml = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = `<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Generating ${isPdf ? 'PDF List' : 'Excel Report'}…`;
    }

    const deptSel = document.getElementById('coordinatorDeptFilter');
    const surveySelect = document.getElementById('coordinatorSurveySelect');
    const surveyId = Number(coordinatorSelectedSurvey?.id || surveySelect?.value || 0);
    const surveyTitle = String(coordinatorSelectedSurvey?.title || 'Alumni Tracer Survey');

    const payload = {
        surveyId,
        surveyTitle,
        batch,
        format,
        departmentFilter: deptSel && deptSel.value !== 'all' ? deptSel.value : 'All Departments',
    };

    try {
        const res = await fetch(coordinatorApiUrl('coordinator/survey-responses/export'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
        });

        if (!res.ok) {
            const errJson = await res.json().catch(() => ({}));
            throw new Error(errJson.message || `Failed to generate ${isPdf ? 'PDF list' : 'Excel report'}.`);
        }

        const blob = await res.blob();
        const disposition = res.headers.get('content-disposition') || '';
        const match = disposition.match(/filename="?([^"]+)"?/i);
        const titleSlug = surveyTitle.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '').toLowerCase() || 'survey_responses';
        const fallbackExt = isPdf ? `batch_${batch}_list.pdf` : `batch_${batch}_report.xlsx`;
        const filename = match ? match[1] : `${titleSlug}_${fallbackExt}`;

        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);

        closeCoordinatorExportModal();
    } catch (err) {
        showCoordinatorExportError(err.message || 'Unable to export Excel report. Please try again.');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = prevHtml;
        }
    }
}
window.confirmCoordinatorBatchExport = confirmCoordinatorBatchExport;

async function initializeCoordinatorResponseDetails() {
    const list = document.getElementById('responseListItems');
    if (!list) return;

    const params = new URLSearchParams(window.location.search);
    const responseId = Number(params.get('responseId'));
    if (!responseId) {
        renderCoordinatorDetailError('No survey response was selected.');
        return;
    }

    if (window.SkeletonLoader) {
        window.SkeletonLoader.mount(list, window.SkeletonLoader.activityList(5));
        const qList = document.getElementById('detailQuestionList');
        if (qList) window.SkeletonLoader.mount(qList, window.SkeletonLoader.responseDetail(4));
        window.SkeletonLoader.setStatLoading(['detailSurveyTitle', 'detailName'], true, '180px');
        window.SkeletonLoader.setStatLoading(['detailTotalResponses', 'detailCompleteResponses', 'detailProgressResponses', 'detailAverageRate'], true, '56px');
    }

    try {
        const detailResult = await fetchCoordinatorJson(`surveys/responses/${encodeURIComponent(responseId)}`);
        const active = detailResult.response;
        const survey = detailResult.survey;
        const listResult = await fetchCoordinatorJson(`surveys/${encodeURIComponent(active.surveyId)}/responses`);
        coordinatorSelectedSurvey = survey;
        coordinatorResponses = Array.isArray(listResult.responses) ? listResult.responses : [];
        renderCoordinatorResponseList(active.id);
        renderCoordinatorResponseDetail(active, survey);
        document.getElementById('detailResponseSearch')?.addEventListener('input', () => renderCoordinatorResponseList(active.id));
        document.getElementById('exportSingleResponse')?.addEventListener('click', () => exportCoordinatorSingleResponse(active, survey));
        const activeIndex = coordinatorResponses.findIndex((response) => Number(response.id) === Number(active.id));
        configureCoordinatorDetailNavigation(activeIndex);
    } catch (error) {
        if (window.SkeletonLoader) {
            const qList = document.getElementById('detailQuestionList');
            if (qList) {
                window.SkeletonLoader.showError(qList, {
                    title: 'Unable to load response details',
                    message: error.message || 'Could not retrieve this survey response.',
                    onRetry: initializeCoordinatorResponseDetails
                });
            }
        }
        renderCoordinatorDetailError(error.message);
    }
}

function renderCoordinatorResponseList(activeId) {
    const list = document.getElementById('responseListItems');
    if (!list) return;
    const query = String(document.getElementById('detailResponseSearch')?.value || '').trim().toLowerCase();
    const visible = coordinatorResponses.filter((response) => [response.alumniName, response.userName, response.respondentEmail]
        .map((value) => String(value || '').toLowerCase()).join(' ').includes(query));

    list.innerHTML = visible.length ? visible.map((response) => {
        const name = response.alumniName || response.userName || 'Alumni respondent';
        const status = getCoordinatorResponseStatus(response);
        const rate = getCoordinatorResponseRate(response);
        const statusClass = status === 'Completed' ? 'completed' : 'progress';
        return `
            <a class="response-list-row ${Number(response.id) === Number(activeId) ? 'active' : ''}" href="SurveyResponseDetails.html?responseId=${Number(response.id)}&surveyId=${Number(response.surveyId)}">
                <span class="mini-initials">${escapeCoordinatorHtml(responseInitials(name) || 'AR')}</span>
                <span><strong>${escapeCoordinatorHtml(name)}</strong><small>${escapeCoordinatorHtml(response.respondentEmail || 'Email unavailable')}</small><small>${escapeCoordinatorHtml(formatCoordinatorDateTime(response.submittedAt))}</small></span>
                <em class="${statusClass}">${status}<b>${rate}%</b></em>
            </a>
        `;
    }).join('') : '<div class="coordinator-table-state">No matching responses.</div>';
    const count = document.getElementById('detailResponseCount');
    if (count) count.textContent = `${visible.length} ${visible.length === 1 ? 'response' : 'responses'}`;
}

function renderCoordinatorResponseDetail(active, survey) {
    const name = active.alumniName || active.userName || 'Alumni respondent';
    const rate = getCoordinatorResponseRate(active);
    const complete = coordinatorResponses.filter((response) => getCoordinatorResponseStatus(response) === 'Completed').length;
    const total = coordinatorResponses.length;
    const average = total ? Math.round(coordinatorResponses.reduce((sum, response) => sum + getCoordinatorResponseRate(response), 0) / total) : 0;
    const setText = (id, value) => { const element = document.getElementById(id); if (element) element.textContent = value; };

    setText('detailSurveyTitle', survey?.title || 'Survey');
    setText('detailSurveyStatus', survey?.status === 'closed' ? 'Closed' : 'Open');
    setText('detailSurveyDates', [formatCoordinatorDate(survey?.openDateTime), formatCoordinatorDate(survey?.closeDateTime)].filter(Boolean).join(' – ') || 'Survey dates unavailable');
    setText('detailTotalResponses', String(total));
    setText('detailCompleteResponses', `${complete} (${total ? Math.round((complete / total) * 100) : 0}%)`);
    setText('detailProgressResponses', `${total - complete} (${total ? Math.round(((total - complete) / total) * 100) : 0}%)`);
    setText('detailAverageRate', `${average}%`);
    setText('detailResponseStatus', getCoordinatorResponseStatus(active));
    setText('detailName', name);
    setText('detailEmail', active.respondentEmail || 'Email unavailable');
    setText('detailCourse', active.course || active.college || 'Program unavailable');
    setText('detailYear', active.graduationYear || '—');
    setText('detailSubmitted', formatCoordinatorDateTime(active.submittedAt));
    setText('detailAlumniId', active.alumniRecordId || 'Unavailable');
    const backLink = document.getElementById('detailBackLink');
    if (backLink) backLink.href = `SurveyResponses.html?surveyId=${Number(active.surveyId)}`;
    const initials = document.querySelector('.initials');
    if (initials) initials.textContent = responseInitials(name) || 'AR';

    const questionList = document.getElementById('detailQuestionList');
    const answers = Array.isArray(active.answers) ? active.answers : [];
    const proofCardHtml = active.employmentProofUrl
        ? `<article style="border-left:4px solid #1b365d;background:#f8fafc;"><b><i class="fas fa-id-badge" aria-hidden="true"></i></b><div><h4>Proof of Employment (Private Attachment)</h4><p><a href="${escapeCoordinatorHtml(active.employmentProofUrl)}" target="_blank" rel="noopener noreferrer" style="color:#1d4ed8;font-weight:600;text-decoration:underline;">View Company ID / Certificate of Employment</a></p></div></article>`
        : '';
    if (questionList) {
        questionList.innerHTML = proofCardHtml + (answers.length ? answers.map((answer, index) => `
            <article><b>${index + 1}</b><div><h4>${escapeCoordinatorHtml(answer.questionText || `Question ${index + 1}`)}</h4><p><span>Answer</span> ${answer.imageUrl ? `<a href="${escapeCoordinatorHtml(answer.imageUrl)}" target="_blank" rel="noopener noreferrer">View uploaded image</a>` : escapeCoordinatorHtml(answer.value || 'No answer')}</p></div></article>
        `).join('') : '<article><div><h4>No saved answers were found for this response.</h4></div></article>');
    }
    const statusElement = document.getElementById('detailResponseStatus');
    if (statusElement) statusElement.className = rate >= 100 ? 'completed' : 'progress';

    // Store active ID for the review modal
    coordinatorActiveResponseId = active.id;

    // Render review state
    renderCoordinatorReviewBanner(active.reviewStatus || 'pending', active.latestReview || null);
}

function configureCoordinatorDetailNavigation(activeIndex) {
    const previous = document.getElementById('previousResponseButton');
    const next = document.getElementById('nextResponseButton');
    const navigate = (response) => {
        if (response) window.location.href = `SurveyResponseDetails.html?responseId=${Number(response.id)}&surveyId=${Number(response.surveyId)}`;
    };
    if (previous) {
        previous.disabled = activeIndex <= 0;
        previous.addEventListener('click', () => navigate(coordinatorResponses[activeIndex - 1]));
    }
    if (next) {
        next.disabled = activeIndex < 0 || activeIndex >= coordinatorResponses.length - 1;
        next.addEventListener('click', () => navigate(coordinatorResponses[activeIndex + 1]));
    }
}

function exportCoordinatorSingleResponse(response, survey) {
    const rows = [['Survey', survey?.title || ''], ['First Name', response.firstName || ''], ['Last Name', response.lastName || ''], ['Email', response.respondentEmail || ''], ['Alumni ID', response.alumniRecordId || ''], ['College', response.college || ''], ['Department', response.course || ''], ['Graduation Year', response.graduationYear || ''], ['Submitted At', response.submittedAt || ''], [], ['Question', 'Answer']];
    (response.answers || []).forEach((answer) => rows.push([answer.questionText || '', answer.value || answer.imageUrl || '']));
    downloadCoordinatorCsv(`survey-response-${Number(response.id)}.csv`, rows);
}

function renderCoordinatorDetailError(message) {
    const list = document.getElementById('responseListItems');
    if (list) list.innerHTML = `<div class="coordinator-table-state"><strong>Unable to load response</strong><span>${escapeCoordinatorHtml(message)}</span></div>`;
    const questions = document.getElementById('detailQuestionList');
    if (questions) questions.innerHTML = `<article><div><h4>${escapeCoordinatorHtml(message)}</h4></div></article>`;
}

// ── Review Modal ──────────────────────────────────────────────
let coordinatorActiveResponseId = null;

function renderCoordinatorReviewBanner(reviewStatus, latestReview) {
    const banner = document.getElementById('detailReviewBanner');
    const icon = document.getElementById('reviewBannerIcon');
    const statusEl = document.getElementById('reviewBannerStatus');
    const metaEl = document.getElementById('reviewBannerMeta');
    const btn = document.getElementById('openReviewModalBtn');
    const btnLabel = document.getElementById('reviewBtnLabel');

    if (!reviewStatus || reviewStatus === 'pending') {
        if (banner) banner.hidden = true;
        if (btnLabel) btnLabel.textContent = 'Review';
        if (btn) { btn.classList.remove('review-btn--reviewed', 'review-btn--revision'); }
        return;
    }

    if (banner) {
        banner.hidden = false;
        const isApproved = reviewStatus === 'approved' || reviewStatus === 'reviewed';
        banner.className = `review-banner review-banner--${isApproved ? 'reviewed' : 'revision'}`;
    }
    if (icon) {
        const isApproved = reviewStatus === 'approved' || reviewStatus === 'reviewed';
        icon.className = isApproved
            ? 'fas fa-circle-check'
            : (reviewStatus === 'rejected' ? 'fas fa-circle-xmark' : 'fas fa-triangle-exclamation');
    }
    if (statusEl) {
        statusEl.textContent = reviewStatus === 'approved' || reviewStatus === 'reviewed'
            ? 'Approved'
            : (reviewStatus === 'rejected' ? 'Rejected' : 'Needs Revision');
    }
    if (metaEl && latestReview) {
        const when = latestReview.reviewedAt ? formatCoordinatorDateTime(latestReview.reviewedAt) : '';
        const who = latestReview.reviewerName || 'Coordinator';
        const comment = latestReview.reviewComment ? ` — "${latestReview.reviewComment}"` : '';
        metaEl.textContent = `By ${who}${when ? `, ${when}` : ''}${comment}`;
    } else if (metaEl) {
        metaEl.textContent = '';
    }
    if (btnLabel) {
        btnLabel.textContent = 'Re-review';
    }
    if (btn) {
        const isApproved = reviewStatus === 'approved' || reviewStatus === 'reviewed';
        btn.classList.remove('review-btn--reviewed', 'review-btn--revision');
        btn.classList.add(isApproved ? 'review-btn--reviewed' : 'review-btn--revision');
    }
}

function openCoordinatorReviewModal(currentStatus) {
    const overlay = document.getElementById('reviewModalOverlay');
    if (!overlay) return;
    // Pre-select current status if already reviewed
    const radioReviewed = document.getElementById('reviewRadioReviewed');
    const radioRevision = document.getElementById('reviewRadioRevision');
    const radioRejected = document.getElementById('reviewRadioRejected');
    const textarea = document.getElementById('reviewCommentTextarea');
    if (radioReviewed) radioReviewed.checked = currentStatus === 'approved' || currentStatus === 'reviewed';
    if (radioRevision) radioRevision.checked = currentStatus === 'needs_revision';
    if (radioRejected) radioRejected.checked = currentStatus === 'rejected';
    if (textarea) textarea.value = '';
    overlay.hidden = false;
    document.body.style.overflow = 'hidden';
}

function closeCoordinatorReviewModal() {
    const overlay = document.getElementById('reviewModalOverlay');
    if (overlay) overlay.hidden = true;
    document.body.style.overflow = '';
}

let __coordActionConfirmPromise = null;
function ensureCoordinatorActionConfirm() {
    if (window.ActionConfirm) return Promise.resolve(window.ActionConfirm);
    if (!__coordActionConfirmPromise) {
        __coordActionConfirmPromise = new Promise((resolve) => {
            const s = document.createElement('script');
            s.src = '../JS/ActionConfirm.js';
            s.onload = () => resolve(window.ActionConfirm || null);
            s.onerror = () => resolve(null);
            document.head.appendChild(s);
        });
    }
    return __coordActionConfirmPromise;
}
void ensureCoordinatorActionConfirm();

async function submitCoordinatorReview() {
    if (!coordinatorActiveResponseId) return;

    const selected = document.querySelector('input[name="reviewStatus"]:checked');
    if (!selected) {
        alert('Please select a review decision before submitting.');
        return;
    }
    const reviewStatus = selected.value;
    const comment = (document.getElementById('reviewCommentTextarea')?.value || '').trim();
    if ((reviewStatus === 'rejected' || reviewStatus === 'needs_revision') && !comment) {
        alert('Please enter remarks explaining why this response is rejected or needs revision.');
        document.getElementById('reviewCommentTextarea')?.focus();
        return;
    }
    const decisionLabel = (reviewStatus === 'approved' || reviewStatus === 'reviewed')
        ? 'Approved'
        : (reviewStatus === 'rejected' ? 'Rejected' : 'Needs Revision');

    const ac = await ensureCoordinatorActionConfirm();
    if (ac) {
        const confirmed = await ac.medium({
            title: 'Submit Survey Review?',
            message: `You are about to mark this alumni survey response as "${decisionLabel}".`,
            record: `Response #${coordinatorActiveResponseId}`,
            consequence: 'This updates the official review status visible to the alumni and in department reports.',
            confirmText: 'Yes, Submit Review',
            icon: 'fa-stamp'
        });
        if (!confirmed) return;
    }

    const submitBtn = document.getElementById('submitReviewBtn');
    if (submitBtn) { submitBtn.disabled = true; submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving…'; }

    try {
        const res = await fetch(coordinatorApiUrl(`surveys/responses/${coordinatorActiveResponseId}/review`), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ review_status: reviewStatus, review_comment: comment }),
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || !data.success) throw new Error(data.message || 'Failed to save review.');

        closeCoordinatorReviewModal();
        const updated = data.response;
        renderCoordinatorReviewBanner(updated?.reviewStatus || reviewStatus, updated?.latestReview || null);
    } catch (err) {
        alert(`Error: ${err.message}`);
    } finally {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.innerHTML = '<i class="fas fa-stamp"></i> Submit Review'; }
    }
}

document.addEventListener('DOMContentLoaded', () => {
    document.getElementById('openReviewModalBtn')?.addEventListener('click', () => {
        let currentStatus = 'pending';
        if (document.getElementById('detailReviewBanner')?.hidden === false) {
            const label = (document.getElementById('reviewBannerStatus')?.textContent || '').trim().toLowerCase();
            if (label === 'approved' || label === 'reviewed') currentStatus = 'approved';
            else if (label === 'rejected') currentStatus = 'rejected';
            else currentStatus = 'needs_revision';
        }
        openCoordinatorReviewModal(currentStatus);
    });
    document.getElementById('closeReviewModalBtn')?.addEventListener('click', closeCoordinatorReviewModal);
    document.getElementById('cancelReviewBtn')?.addEventListener('click', closeCoordinatorReviewModal);
    document.getElementById('submitReviewBtn')?.addEventListener('click', submitCoordinatorReview);
    document.getElementById('reviewModalOverlay')?.addEventListener('click', (e) => {
        if (e.target === e.currentTarget) closeCoordinatorReviewModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') closeCoordinatorReviewModal();
    });
});

/* ============================================================
   Coordinator Overview Dashboard - Department-Scoped Analytics
   ============================================================ */

let coordGradChart = null;
let coordStatusChart = null;
let coordSectorChart = null;
let coordGenderChart = null;
let coordIndustryChart = null;
let coordDashboardPayload = null;
let currentBatchFilter = 'all';
let currentBarMode = 'line'; // 'grouped' | 'stacked'

function initCoordinatorDashboardCharts() {
    const canvasGrads = document.getElementById('graduatesYearChart');
    if (!canvasGrads) return;

    setupCoordinatorControls();
    void loadCoordinatorDashboardData('all');
}

let coordDashboardReqSeq = 0;
async function loadCoordinatorDashboardData(batch = 'all', forceRefresh = false) {
    const reqSeq = ++coordDashboardReqSeq;
    currentBatchFilter = batch || 'all';
    const sk = window.SkeletonLoader;
    const cache = window.AppCache;
    const cacheKey = `dashboard:${currentBatchFilter}`;
    const cached = (!forceRefresh && cache) ? cache.get(cacheKey) : null;
    if (cached) {
        coordDashboardPayload = cached;
        renderCoordinatorBatchPills(Array.isArray(cached.batches) ? cached.batches : []);
        applyDepartmentDashboardData(cached);
        return;
    }

    const isInitialLoad = !coordDashboardPayload;
    const mainHost = document.querySelector('.coordinator-content, .coordinator-main');
    const existingErr = document.getElementById('coordDashboardErrorBanner');
    if (existingErr) existingErr.remove();

    if (sk) {
        if (isInitialLoad) {
            sk.setStatLoading(['kpiTotalGraduates', 'kpiEmploymentRate', 'kpiSurveyResponses', 'kpiDeptPayments'], true, '72px');
            sk.setStatLoading(['kpiGradTrend', 'kpiEmpTrend', 'kpiSurveyTrend', 'kpiPayTrend', 'snapResponseRate', 'snapReviewRate', 'snapPaymentRate'], true, '56px');
            sk.setStatLoading(['kpiGradNote', 'kpiEmpNote', 'kpiSurveyNote', 'kpiPayNote'], true, '130px');
        } else if (mainHost) {
            sk.setRefreshing(mainHost, true);
        }
        sk.setChartLoading('graduatesYearChart', true, { type: 'bar' });
        sk.setChartLoading('employmentStatusChart', true, { type: 'donut' });
        sk.setChartLoading('coordSectorChart', true, { type: 'donut' });
        sk.setChartLoading('coordGenderChart', true, { type: 'bar' });
        sk.setChartLoading('coordIndustryChart', true, { type: 'bar' });
    }

    try {
        const query = currentBatchFilter !== 'all' ? `?batch=${encodeURIComponent(currentBatchFilter)}` : '';
        const res = await fetch(coordinatorApiUrl(`coordinator/dashboard-data${query}`), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' },
        });
        if (!res.ok) throw new Error('Unable to load department dashboard data.');
        const data = await res.json();
        if (reqSeq !== coordDashboardReqSeq) return;
        if (!data?.success) throw new Error(data?.message || 'Unable to load department dashboard data.');

        coordDashboardPayload = data;
        if (cache) cache.set(cacheKey, data, 2 * 60 * 1000);
        renderCoordinatorBatchPills(Array.isArray(data.batches) ? data.batches : []);
        applyDepartmentDashboardData(data);
    } catch (err) {
        const bannerSub = document.getElementById('coordHeaderSubtitle');
        if (bannerSub) bannerSub.textContent = 'Unable to load department records right now.';
        if (sk && mainHost) {
            const errBox = document.createElement('div');
            errBox.id = 'coordDashboardErrorBanner';
            errBox.style.marginBottom = '16px';
            mainHost.prepend(errBox);
            sk.showError(errBox, {
                compact: true,
                title: 'Dashboard data failed to load',
                message: err.message || 'Could not retrieve department analytics.',
                onRetry: () => loadCoordinatorDashboardData(currentBatchFilter)
            });
        }
    } finally {
        if (reqSeq === coordDashboardReqSeq && sk) {
            if (mainHost) sk.setRefreshing(mainHost, false);
            sk.setChartLoading('graduatesYearChart', false);
            sk.setChartLoading('employmentStatusChart', false);
            sk.setChartLoading('coordSectorChart', false);
            sk.setChartLoading('coordGenderChart', false);
            sk.setChartLoading('coordIndustryChart', false);
        }
    }
}

function renderCoordinatorBatchPills(batches) {
    const pillList = document.getElementById('coordBatchPills');
    if (!pillList) return;

    const buttons = [
        `<button class="coord-batch-pill ${currentBatchFilter === 'all' ? 'active' : ''}" data-batch="all" type="button">All Batches</button>`,
        ...batches.map((yr) => {
            const safeYr = escapeCoordinatorHtml(yr);
            return `<button class="coord-batch-pill ${currentBatchFilter === String(yr) ? 'active' : ''}" data-batch="${safeYr}" type="button">${safeYr}</button>`;
        }),
    ];
    pillList.innerHTML = buttons.join('');

    pillList.querySelectorAll('.coord-batch-pill').forEach((btn) => {
        btn.addEventListener('click', () => {
            const nextBatch = btn.dataset.batch || 'all';
            if (nextBatch === currentBatchFilter) return;
            void loadCoordinatorDashboardData(nextBatch);
        });
    });
}

function applyDepartmentDashboardData(data) {
    const collegeLabel = data.college || 'Unassigned College';
    const setText = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.textContent = val;
    };

    setText('coordLockedDeptLabel', collegeLabel);
    setText('coordHeaderSubtitle', data.college
        ? `Showing alumni, employment, survey, and payment records across all departments of ${data.college}.`
        : 'No college is assigned to this coordinator account.');

    const totalGrad = Number(data.totalGraduates || 0);
    const tracedCount = Number(data.tracedCount || 0);
    const tracedRate = Number(data.tracedRate || 0);
    const employedCount = Number(data.employedCount || 0);
    const unemployedCount = Number(data.unemployedCount || 0);
    const notTrackedCount = Number(data.notTrackedCount || 0);
    const employmentRate = Number(data.employmentRate || 0);
    const survey = data.surveySummary || {};
    const payment = data.paymentSummary || {};

    setText('kpiTotalGraduates', totalGrad.toLocaleString());
    setText('kpiGradTrend', `${tracedRate.toFixed(1)}% traced`);
    setText('kpiGradNote', `${tracedCount.toLocaleString()} traced of ${totalGrad.toLocaleString()} in college`);

    setText('kpiEmploymentRate', `${employmentRate.toFixed(1)}%`);
    setText('kpiEmpTrend', `${employedCount.toLocaleString()} employed`);
    setText('kpiEmpNote', `${employedCount.toLocaleString()} employed / ${tracedCount.toLocaleString()} traced`);

    setText('kpiSurveyResponses', Number(survey.totalResponses || 0).toLocaleString());
    setText('kpiSurveyTrend', `${Number(survey.pendingCount || 0).toLocaleString()} pending`);
    setText('kpiSurveyNote', `${Number(survey.reviewedCount || 0).toLocaleString()} reviewed · ${Number(survey.needsRevisionCount || 0).toLocaleString()} needs revision`);

    setText('kpiDeptPayments', Number(payment.totalTransactions || 0).toLocaleString());
    setText('kpiPayTrend', `${Number(payment.pendingCount || 0).toLocaleString()} pending`);
    setText('kpiPayNote', `${Number(payment.verifiedCount || 0).toLocaleString()} verified transactions`);

    setText('chartTotalRecordsBadge', `${totalGrad.toLocaleString()} College Alumni`);

    // Survey snapshot progress bars
    const respRate = Number(survey.responseRate || 0);
    const reviewDenom = Number(survey.totalResponses || 0);
    const reviewPct = reviewDenom > 0 ? Math.round((Number(survey.reviewedCount || 0) / reviewDenom) * 100) : 0;
    const payDenom = Number(payment.totalTransactions || 0);
    const payPct = payDenom > 0 ? Math.round((Number(payment.verifiedCount || 0) / payDenom) * 100) : 0;

    setText('snapResponseRate', `${respRate.toFixed(1)}%`);
    setText('snapReviewRate', `${reviewPct}%`);
    setText('snapPaymentRate', `${Number(payment.verifiedCount || 0)} / ${payDenom}`);

    const barResp = document.getElementById('snapResponseBar');
    const barRev = document.getElementById('snapReviewBar');
    const barPay = document.getElementById('snapPaymentBar');
    if (barResp) barResp.style.width = `${Math.min(100, Math.max(0, respRate))}%`;
    if (barRev) barRev.style.width = `${Math.min(100, Math.max(0, reviewPct))}%`;
    if (barPay) barPay.style.width = `${Math.min(100, Math.max(0, payPct))}%`;

    // Task queue badges
    setText('taskPendingSurveys', `${Number(survey.pendingCount || 0)} Pending`);
    setText('taskRevisionSurveys', `${Number(survey.needsRevisionCount || 0)} Revision`);
    setText('taskNotTrackedAlumni', `${notTrackedCount.toLocaleString()} Untraced`);
    setText('taskPendingPayments', `${Number(payment.pendingCount || 0)} Pending`);

    if (typeof Chart !== 'undefined') {
        Chart.defaults.font.family = "'Plus Jakarta Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif";
        Chart.defaults.color = '#64748b';
        renderGraduatesYearChart(data);
        renderEmploymentStatusChart(data);
        renderCoordSectorChart(data);
        renderCoordGenderChart(data);
        renderCoordIndustryChart(data);
    }
}

function renderGraduatesYearChart(data = coordDashboardPayload) {
    const canvas = document.getElementById('graduatesYearChart');
    const ctx = canvas?.getContext('2d');
    if (!ctx || !canvas || !data) return;

    if (coordGradChart) {
        coordGradChart.destroy();
        coordGradChart = null;
    }

    const cohorts = data.yearCohorts || { labels: [], employed: [], unemployed: [], notTracked: [] };
    const labels = cohorts.labels.length ? cohorts.labels : ['No Cohorts'];
    const employed = cohorts.labels.length ? cohorts.employed : [0];
    const unemployed = cohorts.labels.length ? cohorts.unemployed : [0];
    const notTracked = cohorts.labels.length ? cohorts.notTracked : [0];

    // Professional Line Graph Modes (Count Trend & Employment Rate %)
    if ((currentBarMode === 'line' || currentBarMode === 'rate') && window.GradVisionLineChart) {
        if (currentBarMode === 'rate') {
            const empRates = labels.map((_, i) => {
                const emp = Number(employed[i] || 0);
                const unemp = Number(unemployed[i] || 0);
                const tracked = emp + unemp;
                return tracked > 0 ? Number(((emp / tracked) * 100).toFixed(1)) : 0;
            });
            const tracedRates = labels.map((_, i) => {
                const emp = Number(employed[i] || 0);
                const unemp = Number(unemployed[i] || 0);
                const nt = Number(notTracked[i] || 0);
                const total = emp + unemp + nt;
                return total > 0 ? Number((((emp + unemp) / total) * 100).toFixed(1)) : 0;
            });
            coordGradChart = window.GradVisionLineChart.createLineChart(canvas, {
                labels,
                unit: '%',
                xTitle: 'Graduation Batch',
                yTitle: 'Rate (%)',
                showLegend: true,
                series: [
                    { label: 'Employment Rate', data: empRates, color: 'emerald' },
                    { label: 'Tracer Response Rate', data: tracedRates, color: 'blue' }
                ]
            });
            return;
        }

        coordGradChart = window.GradVisionLineChart.createLineChart(canvas, {
            labels,
            unit: 'alumni',
            xTitle: 'Graduation Batch',
            yTitle: 'Alumni Count',
            showLegend: true,
            series: [
                { label: 'Employed', data: employed, color: 'emerald' },
                { label: 'Unemployed', data: unemployed, color: 'rose' },
                { label: 'Not Tracked', data: notTracked, color: 'slate' }
            ]
        });
        return;
    }

    const isStacked = currentBarMode === 'stacked';

    coordGradChart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels,
            datasets: [
                {
                    label: 'Employed',
                    data: employed,
                    backgroundColor: '#10b981',
                    hoverBackgroundColor: '#059669',
                    borderRadius: 6,
                    borderSkipped: false,
                    barPercentage: isStacked ? 0.6 : 0.7,
                    categoryPercentage: 0.8
                },
                {
                    label: 'Unemployed',
                    data: unemployed,
                    backgroundColor: '#f43f5e',
                    hoverBackgroundColor: '#e11d48',
                    borderRadius: 6,
                    borderSkipped: false,
                    barPercentage: isStacked ? 0.6 : 0.7,
                    categoryPercentage: 0.8
                },
                {
                    label: 'Not Tracked',
                    data: notTracked,
                    backgroundColor: '#94a3b8',
                    hoverBackgroundColor: '#64748b',
                    borderRadius: 6,
                    borderSkipped: false,
                    barPercentage: isStacked ? 0.6 : 0.7,
                    categoryPercentage: 0.8
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 500 },
            interaction: {
                mode: 'index',
                intersect: false
            },
            plugins: {
                legend: {
                    position: 'top',
                    align: 'end',
                    labels: {
                        boxWidth: 12,
                        boxHeight: 12,
                        borderRadius: 3,
                        useBorderRadius: true,
                        font: { size: 12, weight: '600' }
                    }
                }
            },
            scales: {
                x: {
                    stacked: isStacked,
                    grid: { display: false },
                    ticks: { font: { weight: '600' } }
                },
                y: {
                    stacked: isStacked,
                    beginAtZero: true,
                    grid: { color: '#f1f5f9' },
                    ticks: { precision: 0 }
                }
            }
        }
    });
}

function renderEmploymentStatusChart(data = coordDashboardPayload) {
    const ctx = document.getElementById('employmentStatusChart')?.getContext('2d');
    if (!ctx || !data) return;

    if (coordStatusChart) {
        coordStatusChart.destroy();
    }

    const status = data.statusBreakdown || { counts: [0, 0, 0], pcts: ['0.0%', '0.0%', '0.0%'] };
    const total = status.counts.reduce((acc, n) => acc + Number(n || 0), 0);

    coordStatusChart = new Chart(ctx, {
        type: 'doughnut',
        data: {
            labels: ['Employed', 'Unemployed', 'Not Tracked'],
            datasets: [{
                data: total > 0 ? status.counts : [0, 0, 1],
                backgroundColor: total > 0 ? ['#10b981', '#f43f5e', '#94a3b8'] : ['#e2e8f0', '#e2e8f0', '#e2e8f0'],
                borderWidth: 2,
                borderColor: '#ffffff',
                hoverOffset: 6
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '72%',
            animation: { duration: 550 },
            plugins: {
                legend: { display: false },
                tooltip: {
                    enabled: total > 0,
                    backgroundColor: '#0f172a',
                    padding: 12,
                    cornerRadius: 8
                }
            }
        }
    });

    const centerEl = document.getElementById('donutCenterPct');
    if (centerEl) {
        centerEl.textContent = `${Number(data.employmentRate || 0).toFixed(1)}%`;
    }

    const countEls = document.querySelectorAll('[data-status-count]');
    const pctEls = document.querySelectorAll('[data-status-pct]');
    status.counts.forEach((count, i) => {
        if (countEls[i]) countEls[i].textContent = Number(count || 0).toLocaleString();
        if (pctEls[i]) pctEls[i].textContent = status.pcts[i] || '0.0%';
    });
}

const COORD_SECTOR_COLORS = {
    public: '#1b365d',
    private: '#2563eb',
    self_employed: '#10b981',
    ngo: '#f59e0b',
    other: '#64748b',
};

function renderCoordSectorChart(data = coordDashboardPayload) {
    const canvas = document.getElementById('coordSectorChart');
    const containerEl = document.getElementById('coordSectorChartContainer');
    const legendEl = document.getElementById('coordSectorLegend');
    const centerEl = document.getElementById('coordSectorCenterVal');
    const badgeEl = document.getElementById('coordSectorTotalBadge');
    const emptyEl = document.getElementById('coordSectorEmptyState');
    if (!canvas || !data) return;

    if (coordSectorChart) {
        coordSectorChart.destroy();
        coordSectorChart = null;
    }

    const sector = data.sectorAnalytics || { totalAnswered: 0, items: [] };
    const total = Number(sector.totalAnswered || 0);
    const items = Array.isArray(sector.items) ? sector.items.filter((it) => Number(it?.count || 0) > 0) : [];

    if (centerEl) centerEl.textContent = total.toLocaleString();
    if (badgeEl) badgeEl.textContent = `${total.toLocaleString()} Response${total === 1 ? '' : 's'}`;

    if (total === 0 || items.length === 0) {
        if (containerEl) containerEl.hidden = true;
        if (emptyEl) emptyEl.hidden = false;
        if (legendEl) legendEl.innerHTML = '';
        return;
    }

    if (containerEl) containerEl.hidden = false;
    if (emptyEl) emptyEl.hidden = true;

    const labels = items.map((it) => String(it.label || 'Other Sector'));
    const counts = items.map((it) => Number(it.count || 0));
    const colors = items.map((it) => COORD_SECTOR_COLORS[it.key] || '#64748b');

    const ctx = canvas.getContext('2d');
    coordSectorChart = new Chart(ctx, {
        type: 'doughnut',
        data: {
            labels,
            datasets: [{
                data: counts,
                backgroundColor: colors,
                borderWidth: 2,
                borderColor: '#ffffff',
                hoverOffset: 6,
            }],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '72%',
            animation: { duration: 500 },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: '#0f172a',
                    padding: 12,
                    cornerRadius: 8,
                    callbacks: {
                        label: (tipCtx) => {
                            const item = items[tipCtx.dataIndex];
                            const pct = Number(item?.pct || 0).toFixed(1);
                            return ` ${item?.label || ''}: ${Number(item?.count || 0).toLocaleString()} (${pct}%)`;
                        },
                    },
                },
            },
        },
    });

    if (legendEl) {
        legendEl.innerHTML = items.map((it) => {
            const color = COORD_SECTOR_COLORS[it.key] || '#64748b';
            const pct = Number(it.pct || 0).toFixed(1);
            return `
                <div class="coord-legend-row">
                    <div class="coord-legend-info">
                        <span class="coord-swatch" style="background:${color};"></span>
                        <span class="coord-legend-name">${escapeCoordinatorHtml(it.label || 'Other Sector')}</span>
                    </div>
                    <div class="coord-legend-data">
                        <span class="coord-legend-count">${Number(it.count || 0).toLocaleString()}</span>
                        <span class="coord-legend-pct">${pct}%</span>
                    </div>
                </div>
            `;
        }).join('');
    }
}

function renderCoordGenderChart(data = coordDashboardPayload) {
    const canvas = document.getElementById('coordGenderChart');
    const containerEl = document.getElementById('coordGenderChartContainer');
    const pillsEl = document.getElementById('coordGenderPills');
    const badgeEl = document.getElementById('coordGenderTotalBadge');
    const emptyEl = document.getElementById('coordGenderEmptyState');
    if (!canvas || !data) return;

    if (coordGenderChart) {
        coordGenderChart.destroy();
        coordGenderChart = null;
    }

    const gender = data.genderAnalytics || { totalActive: 0, groups: [] };
    const totalActive = Number(gender.totalActive || 0);
    const groups = Array.isArray(gender.groups) ? gender.groups : [];

    if (badgeEl) badgeEl.textContent = `${totalActive.toLocaleString()} Active`;

    if (totalActive === 0 || groups.length === 0) {
        if (containerEl) containerEl.hidden = true;
        if (pillsEl) pillsEl.innerHTML = '';
        if (emptyEl) emptyEl.hidden = false;
        return;
    }

    if (containerEl) containerEl.hidden = false;
    if (emptyEl) emptyEl.hidden = true;

    const labels = groups.map((g) => String(g.label || 'Unspecified'));
    const employed = groups.map((g) => Number(g.employed || 0));
    const unemployed = groups.map((g) => Number(g.unemployed || 0));
    const notTracked = groups.map((g) => Number(g.notTracked || 0));

    const ctx = canvas.getContext('2d');
    coordGenderChart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels,
            datasets: [
                {
                    label: 'Employed',
                    data: employed,
                    backgroundColor: '#10b981',
                    hoverBackgroundColor: '#059669',
                    borderRadius: 6,
                    borderSkipped: false,
                    maxBarThickness: 32,
                },
                {
                    label: 'Unemployed',
                    data: unemployed,
                    backgroundColor: '#f43f5e',
                    hoverBackgroundColor: '#e11d48',
                    borderRadius: 6,
                    borderSkipped: false,
                    maxBarThickness: 32,
                },
                {
                    label: 'Not Tracked',
                    data: notTracked,
                    backgroundColor: '#94a3b8',
                    hoverBackgroundColor: '#64748b',
                    borderRadius: 6,
                    borderSkipped: false,
                    maxBarThickness: 32,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 500 },
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: {
                    position: 'top',
                    align: 'end',
                    labels: {
                        boxWidth: 11,
                        boxHeight: 11,
                        borderRadius: 3,
                        useBorderRadius: true,
                        font: { size: 11.5, weight: '600' },
                    },
                },
                tooltip: {
                    backgroundColor: '#0f172a',
                    padding: 12,
                    cornerRadius: 8,
                },
            },
            scales: {
                x: {
                    grid: { display: false },
                    ticks: { font: { weight: '600', size: 12 } },
                },
                y: {
                    beginAtZero: true,
                    grid: { color: '#f1f5f9' },
                    ticks: { precision: 0 },
                },
            },
        },
    });

    if (pillsEl) {
        pillsEl.innerHTML = groups.map((g) => {
            const label = String(g.label || 'Unspecified');
            const total = Number(g.total || 0);
            const sharePct = Number(g.sharePct || 0).toFixed(1);
            const empRate = Number(g.employmentRate || 0).toFixed(1);
            const tracked = Number(g.tracked || 0);
            const toneClass = label === 'Male' ? 'pill-male' : (label === 'Female' ? 'pill-female' : 'pill-neutral');
            const rateCopy = tracked > 0 ? `${empRate}% employed` : 'No tracked responses yet';
            return `
                <div class="coord-gender-pill ${toneClass}">
                    <span class="cgp-title">${escapeCoordinatorHtml(label)}</span>
                    <span class="cgp-count">${total.toLocaleString()} <small>(${sharePct}%)</small></span>
                    <span class="cgp-rate">${escapeCoordinatorHtml(rateCopy)}</span>
                </div>
            `;
        }).join('');
    }
}

function renderCoordIndustryChart(data = coordDashboardPayload) {
    const canvas = document.getElementById('coordIndustryChart');
    const containerEl = document.getElementById('coordIndustryChartContainer');
    const badgeEl = document.getElementById('coordIndustryTotalBadge');
    const emptyEl = document.getElementById('coordIndustryEmptyState');
    if (!canvas || !data) return;

    if (coordIndustryChart) {
        coordIndustryChart.destroy();
        coordIndustryChart = null;
    }

    const industry = data.industryAnalytics || { totalAnswered: 0, items: [] };
    const total = Number(industry.totalAnswered || 0);
    const items = Array.isArray(industry.items) ? industry.items.filter((it) => Number(it?.count || 0) > 0) : [];

    if (badgeEl) badgeEl.textContent = `${total.toLocaleString()} Respondent${total === 1 ? '' : 's'}`;

    if (total === 0 || items.length === 0) {
        if (containerEl) containerEl.hidden = true;
        if (emptyEl) emptyEl.hidden = false;
        return;
    }

    if (containerEl) {
        containerEl.hidden = false;
        containerEl.style.height = `${Math.max(240, items.length * 42 + 44)}px`;
    }
    if (emptyEl) emptyEl.hidden = true;

    const labels = items.map((it) => String(it.label || 'Other Industry'));
    const counts = items.map((it) => Number(it.count || 0));
    const palette = [
        '#1b365d', '#2563eb', '#0284c7', '#0891b2', '#059669',
        '#10b981', '#d97706', '#ea580c', '#7c3aed', '#64748b',
    ];
    const barColors = items.map((_, i) => palette[i % palette.length]);

    const ctx = canvas.getContext('2d');
    coordIndustryChart = new Chart(ctx, {
        type: 'bar',
        data: {
            labels,
            datasets: [{
                label: 'Employed Alumni',
                data: counts,
                backgroundColor: barColors,
                borderRadius: 6,
                borderSkipped: false,
                maxBarThickness: 26,
            }],
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 500 },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: '#0f172a',
                    padding: 12,
                    cornerRadius: 8,
                    callbacks: {
                        label: (tipCtx) => {
                            const item = items[tipCtx.dataIndex];
                            const pct = Number(item?.pct || 0).toFixed(1);
                            return ` ${Number(item?.count || 0).toLocaleString()} alumni (${pct}%)`;
                        },
                    },
                },
            },
            scales: {
                x: {
                    beginAtZero: true,
                    grid: { color: '#f1f5f9' },
                    ticks: { precision: 0 },
                },
                y: {
                    grid: { display: false },
                    ticks: {
                        font: { size: 12, weight: '600' },
                        color: '#1e293b',
                    },
                },
            },
        },
    });
}

function setupCoordinatorControls() {
    document.querySelectorAll('[data-bar-mode]').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-bar-mode]').forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            currentBarMode = btn.dataset.barMode || 'grouped';
            renderGraduatesYearChart();
        });
    });

    const dashModal = document.getElementById('dashExportBatchModal');
    const dashBatchSelect = document.getElementById('dashExportBatchSelect');
    const dashErrorEl = document.getElementById('dashExportModalError');
    const dashConfirmBtn = document.getElementById('dashExportConfirmBtn');
    const dashCancelBtn = document.getElementById('dashExportCancelBtn');
    const dashCloseBtn = document.getElementById('dashExportModalClose');

    const closeDashExportModal = () => {
        if (dashModal) dashModal.hidden = true;
        if (dashErrorEl) {
            dashErrorEl.hidden = true;
            dashErrorEl.textContent = '';
        }
    };

    const openDashExportModal = () => {
        if (!dashModal || !dashBatchSelect) return;
        const batches = Array.isArray(coordDashboardPayload?.batches) ? coordDashboardPayload.batches : [];
        const options = ['<option value="all">All Graduation Batches</option>'];
        batches.forEach((b) => {
            const val = String(b ?? '').trim();
            if (val !== '') {
                const safeVal = escapeCoordinatorHtml(val);
                options.push(`<option value="${safeVal}">Batch ${safeVal}</option>`);
            }
        });
        dashBatchSelect.innerHTML = options.join('');

        // Pre-select current dashboard batch filter if available
        const activeBatch = String(currentBatchFilter || 'all').trim();
        const hasMatch = Array.from(dashBatchSelect.options).some((opt) => opt.value === activeBatch);
        dashBatchSelect.value = hasMatch ? activeBatch : 'all';

        if (dashErrorEl) {
            dashErrorEl.hidden = true;
            dashErrorEl.textContent = '';
        }
        dashModal.hidden = false;
        dashBatchSelect.focus();
    };

    document.getElementById('btnExportOverview')?.addEventListener('click', () => {
        openDashExportModal();
    });

    dashCancelBtn?.addEventListener('click', closeDashExportModal);
    dashCloseBtn?.addEventListener('click', closeDashExportModal);
    dashModal?.addEventListener('click', (e) => {
        if (e.target === dashModal) closeDashExportModal();
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && dashModal && !dashModal.hidden) {
            closeDashExportModal();
        }
    });

    dashConfirmBtn?.addEventListener('click', async () => {
        const selectedBatch = String(dashBatchSelect?.value || 'all').trim() || 'all';
        const prevHtml = dashConfirmBtn.innerHTML;
        dashConfirmBtn.disabled = true;
        dashConfirmBtn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Generating PDF…';
        if (dashErrorEl) {
            dashErrorEl.hidden = true;
            dashErrorEl.textContent = '';
        }

        try {
            const res = await fetch(coordinatorApiUrl('coordinator/dashboard-summary/export'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    batch: selectedBatch,
                }),
            });

            if (!res.ok) {
                const err = await res.json().catch(() => ({}));
                throw new Error(err.message || 'Unable to generate executive summary PDF.');
            }

            const blob = await res.blob();
            const disposition = res.headers.get('content-disposition') || '';
            const match = disposition.match(/filename="?([^"]+)"?/i);
            const filename = match ? match[1] : 'college-executive-summary.pdf';

            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            link.download = filename;
            document.body.appendChild(link);
            link.click();
            link.remove();
            URL.revokeObjectURL(url);
            closeDashExportModal();
        } catch (err) {
            if (dashErrorEl) {
                dashErrorEl.textContent = err.message || 'Failed to export executive summary PDF.';
                dashErrorEl.hidden = false;
            } else {
                alert(err.message || 'Failed to export executive summary PDF.');
            }
        } finally {
            dashConfirmBtn.disabled = false;
            dashConfirmBtn.innerHTML = prevHtml;
        }
    });
}

document.addEventListener('DOMContentLoaded', () => {
    initCoordinatorDashboardCharts();
});

