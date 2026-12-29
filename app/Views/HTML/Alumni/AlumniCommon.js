let __alumniActionConfirmPromise = null;
function ensureAlumniActionConfirm() {
    if (window.ActionConfirm) return Promise.resolve(window.ActionConfirm);
    if (!__alumniActionConfirmPromise) {
        __alumniActionConfirmPromise = new Promise((resolve) => {
            const s = document.createElement('script');
            s.src = '../JS/ActionConfirm.js';
            s.onload = () => resolve(window.ActionConfirm || null);
            s.onerror = () => resolve(null);
            document.head.appendChild(s);
        });
    }
    return __alumniActionConfirmPromise;
}
void ensureAlumniActionConfirm();

let currentAlumniUser = null;

function alumniUrl(path) {
    return new URL(path, window.location.href).toString();
}

function getRootUrl() {
    return alumniUrl('../');
}

function getSessionUrl() {
    return alumniUrl('../auth/session');
}

function getLogoutUrl() {
    return alumniUrl('../auth/logout');
}

function getEventsUrl() {
    return alumniUrl('../events/list');
}

function getNewsUrl() {
    return alumniUrl('../alumni/news');
}

function getStatisticsUrl() {
    return alumniUrl('../events/statistics');
}

function getSurveyListUrl() {
    return alumniUrl('../surveys/list');
}

function getSurveySubmitUrl(surveyId) {
    return alumniUrl(`../surveys/${encodeURIComponent(surveyId)}/responses`);
}

function getSurveyRespondUrl(surveyId) {
    return alumniUrl(`SurveyRespond.html?id=${encodeURIComponent(surveyId)}`);
}

function getProfileUrl() {
    return alumniUrl('../alumni/profile');
}

function getMyDigitalIdUrl() {
    return alumniUrl('../alumni/my-digital-id');
}

function getDownloadMyDigitalIdUrl(mode = 'sheet') {
    return alumniUrl(`../alumni/my-digital-id/download?mode=${encodeURIComponent(mode)}`);
}

function getUpdateProfileUrl() {
    return alumniUrl('../alumni/update');
}

function getUploadProfilePictureUrl() {
    return alumniUrl('../alumni/profile-picture');
}

function getUploadAlumniIdPictureUrl() {
    return alumniUrl('../alumni/id-picture');
}

function getServeProfilePictureUrl(alumniId) {
    if (alumniId) {
        return alumniUrl(`../alumni/profile-picture?alumni_id=${encodeURIComponent(alumniId)}`);
    }
    return alumniUrl('../alumni/profile-picture');
}

function getStaffDashboardUrl() {
    return alumniUrl('../staff/Dashboard.html');
}

function getDeveloperDashboardUrl() {
    return alumniUrl('../developer/Overview.html');
}

function redirectToLogin() {
    window.location.replace(getRootUrl());
}

async function fetchJson(url, options = {}) {
    const response = await fetch(url, {
        credentials: 'same-origin',
        cache: 'no-store',
        ...options,
    });

    if (!response.ok) {
        throw new Error(`Request failed (${response.status})`);
    }

    return response.json();
}

async function requireAlumni() {
    const cache = window.AppCache;
    try {
        const session = await fetchJson(getSessionUrl());
        if (!session.loggedIn || !session.user) {
            if (cache) cache.clearAll();
            redirectToLogin();
            return null;
        }

        const role = String(session.user.role || '').toLowerCase();
        if (role === 'developer' || role === 'system_admin') {
            if (cache) cache.clearAll();
            window.location.replace(getDeveloperDashboardUrl());
            return null;
        }
        if (role === 'head_admin') {
            if (cache) cache.clearAll();
            window.location.replace(getStaffDashboardUrl());
            return null;
        }

        if (cache) {
            cache.setScope({
                role: 'alumni',
                userId: session.user.id || session.user.email || 'alumni',
                campusId: session.user.campus_id ?? 0,
                collegeId: session.user.college_id ?? 0
            });
            cache.set('display', {
                name: session.user.name || 'Alumni User',
                first_name: session.user.first_name || '',
                role: session.user.role || 'alumni'
            }, 10 * 60 * 1000);
        }

        currentAlumniUser = session.user;
        return session.user;
    } catch (error) {
        if (cache) cache.clearAll();
        redirectToLogin();
        return null;
    }
}

async function loadAlumniProfile(forceRefresh = false) {
    const cache = window.AppCache;
    const cachedProfile = (!forceRefresh && cache) ? cache.get('profile') : null;
    if (cachedProfile) {
        displayProfileData(cachedProfile);
        return;
    }

    const profileSections = document.querySelectorAll('.profile-card, .profile-section, .alumni-profile-card');
    profileSections.forEach((el) => window.SkeletonLoader && window.SkeletonLoader.setRefreshing(el, true));
    try {
        const response = await fetchJson(getProfileUrl());
        if (!response.success) {
            console.error('Failed to load profile:', response.message);
            return;
        }

        if (cache && response.profile) {
            cache.set('profile', response.profile, 5 * 60 * 1000);
        }
        displayProfileData(response.profile);
    } catch (error) {
        console.error('Error loading profile:', error);
        const container = document.querySelector('.alumni-profile-main, .profile-container, .alumni-content');
        if (container && window.SkeletonLoader) {
            let errSlot = document.getElementById('alumniProfileLoadError');
            if (!errSlot) {
                errSlot = document.createElement('div');
                errSlot.id = 'alumniProfileLoadError';
                errSlot.style.marginBottom = '16px';
                container.prepend(errSlot);
            }
            window.SkeletonLoader.showError(errSlot, {
                compact: true,
                title: 'Unable to load profile',
                message: 'Could not retrieve your alumni profile details.',
                onRetry: () => {
                    errSlot.remove();
                    loadAlumniProfile();
                }
            });
        }
    } finally {
        profileSections.forEach((el) => window.SkeletonLoader && window.SkeletonLoader.setRefreshing(el, false));
    }
}

function updateSessionUser(updatedUser) {
    const currentUser = getCurrentUser();
    if (currentUser) {
        // Update the session user data
        Object.assign(currentUser, updatedUser);

        // Update UI elements
        const userNameEl = document.getElementById('alumniUserName');
        if (userNameEl) {
            userNameEl.textContent = `${updatedUser.firstName} ${updatedUser.lastName}`.trim() || 'Alumni User';
        }
    }
}

function getCurrentUser() {
    // Try to get session from cookies first
    const cookies = document.cookie.split(';');
    let sessionCookie = null;

    for (let cookie of cookies) {
        const [name, value] = cookie.trim().split('=');
        if (name === 'ci_session') {
            sessionCookie = value;
            break;
        }
    }

    if (sessionCookie) {
        try {
            // Decode session data from cookie
            const sessionData = atob(sessionCookie);
            const sessionObj = JSON.parse(sessionData);
            return sessionObj.auth_user || null;
        } catch (e) {
            console.error('Error parsing session cookie:', e);
            return null;
        }
    }

    return null;
}

function displayProfileData(profileData) {
    document.getElementById('profileAlumniId').value = profileData.alumni_id || '';
    document.getElementById('profileFirstName').value = profileData.firstName || '';
    document.getElementById('profileLastName').value = profileData.lastName || '';
    document.getElementById('profileEmail').value = profileData.email || '';
    document.getElementById('profileContactNumber').value = profileData.contactNumber || '';
    document.getElementById('profileProvince').value = profileData.province || '';
    document.getElementById('profileMunicipality').value = profileData.municipality || '';
    document.getElementById('profileBarangay').value = profileData.barangay || '';
    document.getElementById('profileGraduationYear').value = profileData.graduationYear || '';
    document.getElementById('profileCollege').value = profileData.college || '';
    document.getElementById('profileCourse').value = profileData.course || '';
}

async function logoutAlumni() {
    const ac = typeof ensureAlumniActionConfirm === 'function'
        ? await ensureAlumniActionConfirm()
        : null;
    const confirmed = ac
        ? await ac.medium({
            title: 'Confirm Logout',
            message: 'Are you sure you want to log out of your Alumni account?',
            confirmText: 'Yes, Log Out',
            cancelText: 'Cancel',
            icon: 'fa-right-from-bracket'
        })
        : window.confirm('Are you sure you want to log out?');
    if (!confirmed) return;

    try {
        await fetch(getLogoutUrl(), {
            method: 'POST',
            credentials: 'same-origin',
        });
    } finally {
        if (window.AppCache) window.AppCache.clearAll();
        redirectToLogin();
    }
}

function updateAlumniAvatarElements(imageUrl) {
    const avatarSpans = document.querySelectorAll('.alumni-avatar');
    avatarSpans.forEach((span) => {
        if (imageUrl) {
            let img = span.querySelector('img.alumni-avatar-img');
            if (!img) {
                span.innerHTML = '';
                img = document.createElement('img');
                img.className = 'alumni-avatar-img';
                img.alt = 'Avatar';
                span.appendChild(img);
            }
            img.src = imageUrl;
            img.onerror = () => {
                span.innerHTML = '<i class="fas fa-user"></i>';
            };
        } else {
            span.innerHTML = '<i class="fas fa-user"></i>';
        }
    });

    // Also sync the Profile page's main avatar card if present
    const profileImg = document.getElementById('profileAvatarImg');
    const profilePlaceholder = document.getElementById('profileAvatarPlaceholder');
    const profileCircle = document.getElementById('profileAvatarCircle');
    if (profileImg && profilePlaceholder) {
        if (imageUrl) {
            profileImg.src = imageUrl;
            profileImg.style.display = 'block';
            profilePlaceholder.style.display = 'none';
            if (profileCircle) {
                profileCircle.classList.add('has-image');
                profileCircle.title = 'Click to view full photo';
            }
            profileImg.onerror = () => {
                profileImg.style.display = 'none';
                profilePlaceholder.style.display = 'block';
                if (profileCircle) {
                    profileCircle.classList.remove('has-image');
                    profileCircle.title = 'Upload photo';
                }
            };
        } else {
            profileImg.style.display = 'none';
            profilePlaceholder.style.display = 'block';
            if (profileCircle) {
                profileCircle.classList.remove('has-image');
                profileCircle.title = 'Upload photo';
            }
        }
    }
}

async function loadAlumniAvatars() {
    const url = getServeProfilePictureUrl();
    try {
        const res = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
        if (res.ok && (res.headers.get('Content-Type') || '').startsWith('image/')) {
            const cacheBustUrl = url + (url.includes('?') ? '&' : '?') + '_t=' + Date.now();
            updateAlumniAvatarElements(cacheBustUrl);
        } else {
            updateAlumniAvatarElements(null);
        }
    } catch {
        updateAlumniAvatarElements(null);
    }
}

function injectAlumniUser(user) {
    const welcomeName = document.getElementById('welcomeName');
    const displayName = user?.name || 'Alumni User';
    const displayRole = (user?.role || 'alumni').replace('_', ' ');

    document.querySelectorAll('[data-alumni-user-name]').forEach((element) => {
        element.removeAttribute('aria-busy');
        element.textContent = displayName;
    });

    document.querySelectorAll('[data-alumni-user-role]').forEach((element) => {
        element.removeAttribute('aria-busy');
        element.textContent = displayRole;
    });

    if (welcomeName) {
        welcomeName.removeAttribute('aria-busy');
        welcomeName.textContent = user?.first_name || user?.name || 'Alumni';
    }

    document.querySelectorAll('[data-logout-button]').forEach((button) => {
        if (button.dataset.bound === 'true') return;
        button.addEventListener('click', logoutAlumni);
        button.dataset.bound = 'true';
    });

    loadAlumniAvatars();
    setupSidebarMenu();
    setupProfileDropdown();
}

/* ==========================================================================
   Alumni Side - View My Alumni Digital ID Modal (Desktop Dual + Mobile Flip)
   ========================================================================== */
function ensureMyAlumniDigitalIdModal() {
    let modal = document.getElementById('myAlumniDigitalIdModal');
    if (modal) return modal;

    modal = document.createElement('div');
    modal.id = 'myAlumniDigitalIdModal';
    modal.className = 'alumni-my-id-modal';
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.setAttribute('aria-labelledby', 'myAlumniDigitalIdTitle');
    modal.hidden = true;

    modal.innerHTML = `
        <div class="alumni-my-id-dialog">
            <div class="alumni-my-id-header">
                <div>
                    <h3 id="myAlumniDigitalIdTitle">My Alumni Digital ID</h3>
                    <p id="myAlumniDigitalIdSubtitle">Official USTP Alumni Association Digital Identification</p>
                </div>
                <button type="button" class="alumni-my-id-close-icon" onclick="closeMyAlumniDigitalIdModal()" aria-label="Close Digital ID">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="alumni-my-id-body">
                <div id="myAlumniIdLoading" class="alumni-my-id-state" hidden>
                    <i class="fas fa-circle-notch fa-spin"></i>
                    <span>Loading your Alumni Digital ID...</span>
                </div>
                <div id="myAlumniIdUnavailable" class="alumni-my-id-unavailable" hidden>
                    <i class="fas fa-id-card"></i>
                    <h4>Digital ID Not Yet Available</h4>
                    <p id="myAlumniIdUnavailableMsg">Your Digital ID is not yet available. Please contact the Alumni Office.</p>
                </div>

                <!-- Professional Alumni ID Photo Prompt (stored separately in AlumniCardPicture) -->
                <div id="myAlumniIdPhotoPrompt" class="alumni-id-prompt" hidden>
                    <div class="alumni-id-prompt-icon">
                        <i class="fas fa-id-badge" aria-hidden="true"></i>
                    </div>
                    <h4 id="myAlumniIdPromptHeading">Upload a Professional Photo for Your Alumni ID</h4>
                    <p class="alumni-id-prompt-desc">
                        Your Alumni ID uses a dedicated formal photo stored separately from your regular profile picture, so you can freely change your profile picture anytime without affecting your Alumni ID.
                    </p>
                    <div class="alumni-id-prompt-tips">
                        <span><i class="fas fa-check-circle" aria-hidden="true"></i> Clear front-facing headshot</span>
                        <span><i class="fas fa-check-circle" aria-hidden="true"></i> Plain / neat background</span>
                        <span><i class="fas fa-check-circle" aria-hidden="true"></i> Formal or smart attire</span>
                    </div>
                    <div class="alumni-id-prompt-preview-box" id="myAlumniIdPromptPreviewBox" onclick="document.getElementById('myAlumniIdPhotoInput').click()" role="button" tabindex="0">
                        <img id="myAlumniIdPromptPreviewImg" src="" alt="Selected Alumni ID Photo Preview" hidden>
                        <div id="myAlumniIdPromptPlaceholder" class="alumni-id-prompt-placeholder">
                            <i class="fas fa-camera" aria-hidden="true"></i>
                            <span>Tap to select a professional photo</span>
                            <small>JPG, PNG, or WEBP · Max 5 MB</small>
                        </div>
                    </div>
                    <input type="file" id="myAlumniIdPhotoInput" accept="image/jpeg,image/png,image/webp" hidden>
                    <div id="myAlumniIdPhotoFeedback" class="alumni-id-prompt-feedback" hidden></div>
                    <div class="alumni-id-prompt-actions">
                        <button type="button" class="alumni-id-prompt-btn is-secondary" id="myAlumniIdSkipBtn" onclick="skipAlumniIdPhotoPrompt()">
                            Skip for Now
                        </button>
                        <button type="button" class="alumni-id-prompt-btn is-outline" id="myAlumniIdChooseBtn" onclick="document.getElementById('myAlumniIdPhotoInput').click()">
                            <i class="fas fa-image" aria-hidden="true"></i> Choose Photo
                        </button>
                        <button type="button" class="alumni-id-prompt-btn is-primary" id="myAlumniIdUploadBtn" onclick="uploadSelectedAlumniIdPhoto()" disabled>
                            <i class="fas fa-cloud-arrow-up" aria-hidden="true"></i> Save &amp; View Alumni ID
                        </button>
                    </div>
                </div>

                <div id="myAlumniIdContent" class="alumni-my-id-content" hidden>
                    <div id="myAlumniIdDetailsNotice" hidden style="margin-bottom:12px;padding:10px 14px;border-radius:10px;background:#fefce8;border:1px solid #fde68a;color:#854d0e;font-size:12.5px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                        <span><i class="fas fa-circle-info" aria-hidden="true" style="margin-right:6px;"></i>Optional Digital ID details (date of birth / emergency contact) are not yet filled in. Complete them in My Profile to display them on the back of your ID.</span>
                        <a href="Profile.html" style="font-weight:700;color:#1b365d;text-decoration:underline;white-space:nowrap;">Complete in My Profile</a>
                    </div>
                    <div id="myAlumniIdStage" class="alumni-my-id-stage" tabindex="0" role="button" aria-label="Alumni Digital ID Card (tap to flip on mobile)">
                        <!-- FRONT SIDE -->
                        <div class="alumni-my-id-face alumni-my-id-face--front">
                            <div class="alumni-my-id-side-label">
                                <span class="alumni-my-id-side-pill">FRONT SIDE</span>
                            </div>
                            <div class="alumni-ustp-card alumni-ustp-front">
                                <div class="alumni-ustp-front-header">
                                    <div class="alumni-ustp-front-header-glow" aria-hidden="true"></div>
                                    <div class="alumni-ustp-front-logo-wrap">
                                        <img id="myIdOfficialLogo" src="../images/ustp-alumni-logo.jpg" alt="USTP Alumni Association Logo">
                                    </div>
                                    <div class="alumni-ustp-front-brand">
                                        <div class="alumni-ustp-front-brand-title">USTP ALUMNI ASSOCIATION</div>
                                        <div class="alumni-ustp-front-brand-sub" id="myIdCampusLabel">OFFICIAL ALUMNI IDENTIFICATION</div>
                                    </div>
                                </div>
                                <div class="alumni-ustp-gold-bar" aria-hidden="true"></div>

                                <div class="alumni-ustp-front-body">
                                    <div class="alumni-ustp-front-photo-frame">
                                        <img id="myIdPhotoImg" class="alumni-ustp-front-photo-img" src="" alt="Alumni Photograph" hidden>
                                        <div id="myIdAvatarFallback" class="alumni-ustp-front-photo-fallback">GV</div>
                                    </div>

                                    <div class="alumni-ustp-front-info">
                                        <div class="alumni-ustp-front-top-copy">
                                            <div class="alumni-ustp-front-member">LIFETIME MEMBER</div>
                                            <div class="alumni-ustp-front-name" id="myIdFullName">—</div>
                                            <div class="alumni-ustp-front-course" id="myIdFrontCourse">—</div>
                                        </div>

                                        <div class="alumni-ustp-front-meta-strip">
                                            <div class="alumni-ustp-front-id-col">
                                                <span class="alumni-ustp-front-meta-lbl">ALUMNI ID NO.</span>
                                                <span class="alumni-ustp-front-id-num" id="myIdNumber">—</span>
                                            </div>
                                            <div class="alumni-ustp-front-batch" id="myIdBatch">BATCH —</div>
                                        </div>
                                    </div>
                                </div>

                                <div class="alumni-ustp-front-footer">
                                    <span>UNIVERSITY OF SCIENCE AND TECHNOLOGY OF SOUTHERN PHILIPPINES</span>
                                    <span class="alumni-ustp-front-footer-tag">VERIFIED</span>
                                </div>
                            </div>
                        </div>

                        <!-- BACK SIDE -->
                        <div class="alumni-my-id-face alumni-my-id-face--back">
                            <div class="alumni-my-id-side-label">
                                <span class="alumni-my-id-side-pill is-back">BACK SIDE</span>
                            </div>
                            <div class="alumni-ustp-card alumni-ustp-back">
                                <div class="alumni-ustp-back-header">
                                    <span class="alumni-ustp-back-header-left">PERSONAL DETAILS</span>
                                    <span class="alumni-ustp-back-header-tag">OFFICIAL RECORD</span>
                                </div>
                                <div class="alumni-ustp-gold-bar" aria-hidden="true"></div>

                                <div class="alumni-ustp-back-body">
                                    <div class="alumni-ustp-back-details">
                                        <div class="alumni-ustp-back-pair">
                                            <div class="alumni-ustp-back-field">
                                                <span class="alumni-ustp-back-lbl">SEX</span>
                                                <span class="alumni-ustp-back-val" id="myIdSex">—</span>
                                            </div>
                                            <div class="alumni-ustp-back-field">
                                                <span class="alumni-ustp-back-lbl">BIRTHDATE</span>
                                                <span class="alumni-ustp-back-val" id="myIdBirthdate">—</span>
                                            </div>
                                        </div>
                                        <div class="alumni-ustp-back-field">
                                            <span class="alumni-ustp-back-lbl">DEGREE / PROGRAM</span>
                                            <span class="alumni-ustp-back-val is-clamp-2" id="myIdCourse">—</span>
                                        </div>
                                        <div class="alumni-ustp-back-field">
                                            <span class="alumni-ustp-back-lbl">CONTACT NUMBER</span>
                                            <span class="alumni-ustp-back-val" id="myIdContact">—</span>
                                        </div>
                                        <div class="alumni-ustp-back-field">
                                            <span class="alumni-ustp-back-lbl">HOME ADDRESS</span>
                                            <span class="alumni-ustp-back-val is-clamp-2" id="myIdAddress">—</span>
                                        </div>
                                        <div class="alumni-ustp-back-emergency">
                                            <span class="alumni-ustp-back-em-lbl">IN CASE OF EMERGENCY, PLEASE CONTACT</span>
                                            <div class="alumni-ustp-back-em-val" id="myIdEmergencyName">—</div>
                                            <div class="alumni-ustp-back-em-num" id="myIdEmergencyNumber">—</div>
                                        </div>
                                    </div>

                                    <div class="alumni-ustp-back-side">
                                        <div class="alumni-ustp-back-cert">
                                            THE BEARER WHOSE PICTURE APPEARS HEREIN IS A BONA FIDE MEMBER OF
                                            <strong id="myIdAssocName">USTP ALUMNI ASSOCIATION</strong>.
                                        </div>

                                        <div class="alumni-ustp-back-sig-block">
                                            <div class="alumni-ustp-back-sig-line">
                                                <svg class="alumni-ustp-back-sig-svg" viewBox="0 0 140 52" aria-hidden="true">
                                                    <path d="M22,38 C28,12 42,6 44,18 C46,28 32,36 30,26 C28,18 46,16 56,14 C54,28 50,42 54,44 C58,46 66,22 72,20 C76,18 70,36 78,34 C84,32 90,22 96,24 C100,25 94,35 104,33 C112,31 118,27 128,26" fill="none" stroke="#1b365d" stroke-width="2.1" stroke-linecap="round" stroke-linejoin="round"/>
                                                    <path d="M40,42 C62,38 88,36 118,39" fill="none" stroke="#1b365d" stroke-width="1.3" stroke-linecap="round"/>
                                                </svg>
                                            </div>
                                            <div class="alumni-ustp-back-sig-name" id="myIdSignatoryName">AUTHORIZED SIGNATORY</div>
                                            <div class="alumni-ustp-back-sig-title" id="myIdSignatoryTitle">USTP ALUMNI ASSOCIATION</div>
                                        </div>
                                    </div>
                                </div>

                                <div class="alumni-ustp-back-bottom-bar" aria-hidden="true"></div>
                            </div>
                        </div>
                    </div>

                    <button type="button" class="alumni-my-id-mobile-hint" onclick="toggleMyAlumniIdFlip()">
                        <i class="fas fa-rotate" aria-hidden="true"></i>
                        <span id="myAlumniIdFlipHintText">Tap to View Back Side</span>
                    </button>
                </div>
            </div>
            <div class="alumni-my-id-footer">
                <button type="button" class="alumni-my-id-photo-btn" id="myAlumniIdChangePhotoBtn" onclick="openAlumniIdPhotoPrompt(true)" hidden>
                    <i class="fas fa-camera" aria-hidden="true"></i>
                    <span>Update ID Photo</span>
                </button>
                <div class="alumni-my-id-footer-right">
                    <button type="button" class="alumni-my-id-export-btn" id="myAlumniIdExportBtn" onclick="exportMyAlumniDigitalIdPdf()" hidden>
                        <i class="fas fa-file-pdf" aria-hidden="true"></i>
                        <span>Export ID (PDF)</span>
                    </button>
                    <button type="button" class="alumni-my-id-close-btn" onclick="closeMyAlumniDigitalIdModal()">Close</button>
                </div>
            </div>
        </div>
    `;

    modal.addEventListener('click', (event) => {
        if (event.target === modal) {
            closeMyAlumniDigitalIdModal();
        }
    });

    const stage = modal.querySelector('#myAlumniIdStage');
    if (stage) {
        stage.addEventListener('click', () => {
            if (window.matchMedia('(max-width: 768px)').matches) {
                toggleMyAlumniIdFlip();
            }
        });
        stage.addEventListener('keydown', (event) => {
            if ((event.key === 'Enter' || event.key === ' ') && window.matchMedia('(max-width: 768px)').matches) {
                event.preventDefault();
                toggleMyAlumniIdFlip();
            }
        });
    }

    const photoInput = modal.querySelector('#myAlumniIdPhotoInput');
    if (photoInput) {
        photoInput.addEventListener('change', handleAlumniIdPhotoFileSelect);
    }

    document.body.appendChild(modal);
    return modal;
}

let __pendingAlumniIdPhotoFile = null;
let __currentDigitalIdData = null;

function setAlumniIdPromptFeedback(message, type = 'error', issues = []) {
    const el = document.getElementById('myAlumniIdPhotoFeedback');
    if (!el) return;
    if (!message) {
        el.hidden = true;
        el.innerHTML = '';
        return;
    }
    el.className = 'alumni-id-prompt-feedback is-' + type;
    el.setAttribute('role', type === 'error' ? 'alert' : 'status');
    const cleanIssues = Array.isArray(issues) ? issues.filter((i) => String(i || '').trim() !== '') : [];
    const issuesHtml = cleanIssues.length > 0
        ? `<ul class="alumni-id-prompt-issues">${cleanIssues.map((i) => `<li>${escapeHtml(i)}</li>`).join('')}</ul>`
        : '';
    el.innerHTML = `<div class="alumni-id-prompt-fb-msg">${escapeHtml(message)}</div>${issuesHtml}`;
    el.hidden = false;
    if (typeof el.scrollIntoView === 'function') {
        el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
}

function openAlumniIdPhotoPrompt(isUpdateMode = false) {
    const promptEl = document.getElementById('myAlumniIdPhotoPrompt');
    const contentEl = document.getElementById('myAlumniIdContent');
    const changeBtn = document.getElementById('myAlumniIdChangePhotoBtn');
    const headingEl = document.getElementById('myAlumniIdPromptHeading');
    const skipBtn = document.getElementById('myAlumniIdSkipBtn');
    const uploadBtn = document.getElementById('myAlumniIdUploadBtn');
    const previewImg = document.getElementById('myAlumniIdPromptPreviewImg');
    const placeholder = document.getElementById('myAlumniIdPromptPlaceholder');
    const input = document.getElementById('myAlumniIdPhotoInput');

    __pendingAlumniIdPhotoFile = null;
    if (input) input.value = '';
    if (uploadBtn) {
        uploadBtn.disabled = true;
        uploadBtn.innerHTML = '<i class="fas fa-cloud-arrow-up" aria-hidden="true"></i> Save &amp; View Alumni ID';
    }
    setAlumniIdPromptFeedback('');

    const existingUrl = __currentDigitalIdData?.id_picture_url || '';
    if (isUpdateMode && existingUrl && previewImg && placeholder) {
        previewImg.src = existingUrl;
        previewImg.hidden = false;
        placeholder.hidden = true;
    } else if (previewImg && placeholder) {
        previewImg.removeAttribute('src');
        previewImg.hidden = true;
        placeholder.hidden = false;
    }

    if (headingEl) {
        headingEl.textContent = isUpdateMode
            ? 'Update Your Professional Alumni ID Photo'
            : 'Upload a Professional Photo for Your Alumni ID';
    }
    if (skipBtn) {
        skipBtn.textContent = isUpdateMode ? 'Back to Alumni ID' : 'Skip for Now';
    }

    if (contentEl) contentEl.hidden = true;
    if (changeBtn) changeBtn.hidden = true;
    const exportBtn = document.getElementById('myAlumniIdExportBtn');
    if (exportBtn) exportBtn.hidden = true;
    if (promptEl) promptEl.hidden = false;
}

function skipAlumniIdPhotoPrompt() {
    const promptEl = document.getElementById('myAlumniIdPhotoPrompt');
    const contentEl = document.getElementById('myAlumniIdContent');
    const changeBtn = document.getElementById('myAlumniIdChangePhotoBtn');
    const exportBtn = document.getElementById('myAlumniIdExportBtn');
    if (promptEl) promptEl.hidden = true;
    if (contentEl) contentEl.hidden = false;
    if (changeBtn) changeBtn.hidden = false;
    if (exportBtn) exportBtn.hidden = false;
}

async function exportMyAlumniDigitalIdPdf() {
    const btn = document.getElementById('myAlumniIdExportBtn');
    const originalHtml = btn ? btn.innerHTML : '';
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i><span>Exporting…</span>';
    }
    try {
        const res = await fetch(getDownloadMyDigitalIdUrl('sheet'), {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (!res.ok) {
            const errJson = await res.json().catch(() => ({}));
            alert(errJson.message || 'Unable to export your Digital ID right now. Please try again.');
            return;
        }
        const blob = await res.blob();
        const cd = res.headers.get('content-disposition') || '';
        const match = cd.match(/filename="?([^"]+)"?/i);
        const filename = match ? match[1] : `Alumni_Digital_ID_${__currentDigitalIdData?.alumni_id || 'Copy'}.pdf`;

        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1500);
    } catch {
        alert('Network error while exporting your Digital ID. Please try again.');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = originalHtml || '<i class="fas fa-file-pdf" aria-hidden="true"></i><span>Export ID (PDF)</span>';
        }
    }
}
window.exportMyAlumniDigitalIdPdf = exportMyAlumniDigitalIdPdf;

function handleAlumniIdPhotoFileSelect(event) {
    const file = event.target.files && event.target.files[0];
    if (!file) return;

    const allowed = ['image/jpeg', 'image/png', 'image/webp'];
    if (!allowed.includes(file.type)) {
        setAlumniIdPromptFeedback('Please select a JPG, PNG, or WEBP image.', 'error');
        event.target.value = '';
        return;
    }
    if (file.size > 5 * 1024 * 1024) {
        setAlumniIdPromptFeedback('Image file must be 5 MB or smaller.', 'error');
        event.target.value = '';
        return;
    }

    __pendingAlumniIdPhotoFile = file;
    setAlumniIdPromptFeedback('');

    const previewImg = document.getElementById('myAlumniIdPromptPreviewImg');
    const placeholder = document.getElementById('myAlumniIdPromptPlaceholder');
    const uploadBtn = document.getElementById('myAlumniIdUploadBtn');

    const reader = new FileReader();
    reader.onload = (e) => {
        if (previewImg) {
            previewImg.src = e.target.result;
            previewImg.hidden = false;
        }
        if (placeholder) placeholder.hidden = true;
    };
    reader.readAsDataURL(file);

    if (uploadBtn) uploadBtn.disabled = false;
}

async function uploadSelectedAlumniIdPhoto() {
    if (!__pendingAlumniIdPhotoFile) {
        setAlumniIdPromptFeedback('Please choose a professional photo first.', 'error');
        return;
    }

    const uploadBtn = document.getElementById('myAlumniIdUploadBtn');
    if (uploadBtn) {
        uploadBtn.disabled = true;
        uploadBtn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Auto-Centering &amp; Uploading…';
    }
    setAlumniIdPromptFeedback('');

    const formData = new FormData();
    formData.append('alumni_id_picture', __pendingAlumniIdPhotoFile);

    try {
        const res = await fetch(getUploadAlumniIdPictureUrl(), {
            method: 'POST',
            credentials: 'same-origin',
            body: formData,
        });
        const result = await res.json().catch(() => ({}));
        if (!res.ok || !result.success) {
            setAlumniIdPromptFeedback(
                result.message || 'Unable to upload Alumni ID photo. Please try again.',
                'error',
                result.issues || []
            );
            if (uploadBtn) {
                uploadBtn.disabled = false;
                uploadBtn.innerHTML = '<i class="fas fa-cloud-arrow-up" aria-hidden="true"></i> Save &amp; View Alumni ID';
            }
            return;
        }

        const freshUrl = (result.alumni_id_picture_url || alumniUrl('../alumni/id-picture')) + '?_t=' + Date.now();
        if (window.AppCache) {
            window.AppCache.invalidate(['digital_id', 'profile']);
        }
        if (__currentDigitalIdData) {
            __currentDigitalIdData = {
                ...__currentDigitalIdData,
                has_id_picture: true,
                id_picture_url: freshUrl,
                has_profile_picture: true,
                profile_picture_url: freshUrl,
            };
            populateMyAlumniDigitalId(__currentDigitalIdData);
        }

        __pendingAlumniIdPhotoFile = null;
        skipAlumniIdPhotoPrompt();
    } catch {
        setAlumniIdPromptFeedback('Network error while uploading. Please try again.', 'error');
        if (uploadBtn) {
            uploadBtn.disabled = false;
            uploadBtn.innerHTML = '<i class="fas fa-cloud-arrow-up" aria-hidden="true"></i> Save &amp; View Alumni ID';
        }
    }
}

window.openAlumniIdPhotoPrompt = openAlumniIdPhotoPrompt;
window.skipAlumniIdPhotoPrompt = skipAlumniIdPhotoPrompt;
window.uploadSelectedAlumniIdPhoto = uploadSelectedAlumniIdPhoto;

function toggleMyAlumniIdFlip(forceFlipped) {
    const stage = document.getElementById('myAlumniIdStage');
    const hintText = document.getElementById('myAlumniIdFlipHintText');
    if (!stage) return;

    const isFlipped = typeof forceFlipped === 'boolean'
        ? forceFlipped
        : !stage.classList.contains('is-flipped');

    stage.classList.toggle('is-flipped', isFlipped);
    if (hintText) {
        hintText.textContent = isFlipped
            ? 'Tap to View Front Side'
            : 'Tap to View Back Side';
    }
}

async function openMyAlumniDigitalIdModal(forceRefresh = false) {
    const modal = ensureMyAlumniDigitalIdModal();
    const loadingEl = document.getElementById('myAlumniIdLoading');
    const unavailableEl = document.getElementById('myAlumniIdUnavailable');
    const unavailableMsg = document.getElementById('myAlumniIdUnavailableMsg');
    const contentEl = document.getElementById('myAlumniIdContent');
    const cache = window.AppCache;

    const promptEl = document.getElementById('myAlumniIdPhotoPrompt');
    const changeBtn = document.getElementById('myAlumniIdChangePhotoBtn');
    const exportBtn = document.getElementById('myAlumniIdExportBtn');

    toggleMyAlumniIdFlip(false);
    if (unavailableEl) unavailableEl.hidden = true;
    if (promptEl) promptEl.hidden = true;
    if (changeBtn) changeBtn.hidden = true;
    if (exportBtn) exportBtn.hidden = true;
    modal.hidden = false;
    document.body.style.overflow = 'hidden';

    const showDigitalIdOrPrompt = (alumniData) => {
        __currentDigitalIdData = alumniData;
        populateMyAlumniDigitalId(alumniData);
        if (!alumniData.has_id_picture) {
            openAlumniIdPhotoPrompt(false);
        } else {
            if (promptEl) promptEl.hidden = true;
            if (contentEl) contentEl.hidden = false;
            if (changeBtn) changeBtn.hidden = false;
            if (exportBtn) exportBtn.hidden = false;
        }
    };

    const cachedId = (!forceRefresh && cache) ? cache.get('digital_id') : null;
    if (cachedId) {
        if (loadingEl) loadingEl.hidden = true;
        showDigitalIdOrPrompt(cachedId);
        return;
    }

    if (contentEl) contentEl.hidden = true;
    if (loadingEl) {
        if (window.SkeletonLoader) {
            loadingEl.innerHTML = window.SkeletonLoader.form(3, { actions: false });
        }
        loadingEl.hidden = false;
    }

    try {
        const res = await fetch(getMyDigitalIdUrl(), {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' },
        });
        const payload = await res.json().catch(() => ({}));

        if (loadingEl) loadingEl.hidden = true;

        if (!res.ok || !payload.success) {
            if (unavailableMsg) {
                unavailableMsg.textContent = payload.message || 'Unable to load your Digital ID right now. Please try again.';
            }
            if (unavailableEl) unavailableEl.hidden = false;
            return;
        }

        if (payload.available !== true || !payload.alumni) {
            if (unavailableMsg) {
                unavailableMsg.textContent = payload.message || 'Your Digital ID is not yet available. Please contact the Alumni Office.';
            }
            if (unavailableEl) unavailableEl.hidden = false;
            return;
        }

        if (cache) cache.set('digital_id', payload.alumni, 5 * 60 * 1000);
        showDigitalIdOrPrompt(payload.alumni);
    } catch (err) {
        if (loadingEl) loadingEl.hidden = true;
        if (unavailableMsg) {
            unavailableMsg.textContent = 'Unable to load your Digital ID right now. Please try again.';
        }
        if (unavailableEl) unavailableEl.hidden = false;
    }
}

function populateMyAlumniDigitalId(data) {
    const setTxt = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.textContent = val;
    };

    const fullName = String(data.full_name || '').trim() || 'ALUMNI MEMBER';
    const alumniId = String(data.alumni_id || '').trim() || '—';
    const batchYear = String(data.graduation_year || '').trim() || '—';
    const initials = String(data.initials || 'GV').trim() || 'GV';

    setTxt('myAlumniDigitalIdSubtitle', `${fullName} · ID: ${alumniId}`);
    setTxt('myIdFullName', fullName.toUpperCase());
    setTxt('myIdNumber', alumniId);
    setTxt('myIdBatch', `BATCH ${batchYear}`);
    setTxt('myIdAvatarFallback', initials);

    const campusClean = String(data.campus || '').trim().toUpperCase();
    setTxt('myIdCampusLabel', campusClean ? `${campusClean} CAMPUS · OFFICIAL ALUMNI ID` : 'OFFICIAL ALUMNI IDENTIFICATION');
    const courseUpper = String(data.course || '').trim().toUpperCase();
    setTxt('myIdFrontCourse', courseUpper || String(data.college || '').trim().toUpperCase() || 'USTP ALUMNUS');

    const logoEl = document.getElementById('myIdOfficialLogo');
    if (logoEl && data.logo_url) {
        logoEl.src = data.logo_url;
    }

    const photoImg = document.getElementById('myIdPhotoImg');
    const avatarFallback = document.getElementById('myIdAvatarFallback');
    if (photoImg && avatarFallback) {
        const photoUrl = String(data.profile_picture_url || '').trim();
        if (photoUrl) {
            photoImg.onload = () => {
                photoImg.hidden = false;
                avatarFallback.hidden = true;
            };
            photoImg.onerror = () => {
                photoImg.hidden = true;
                avatarFallback.hidden = false;
            };
            photoImg.src = photoUrl;
        } else {
            photoImg.removeAttribute('src');
            photoImg.hidden = true;
            avatarFallback.hidden = false;
        }
    }

    setTxt('myIdSex', String(data.sex || '').trim() || '—');
    setTxt('myIdBirthdate', String(data.birthdate || '').trim() || '—');
    setTxt('myIdCourse', String(data.course || '').trim().toUpperCase() || '—');
    setTxt('myIdContact', String(data.contact_number || '').trim() || '—');
    setTxt('myIdAddress', String(data.home_address || '').trim() || '—');
    setTxt('myIdEmergencyName', String(data.emergency_contact_name || '').trim() || '—');
    setTxt('myIdEmergencyNumber', String(data.emergency_contact_number || '').trim() || '—');

    const assocName = String(data.assoc_name || '').trim() || 'USTP ALUMNI ASSOCIATION';
    const signatoryName = String(data.signatory_name || '').trim() || 'AUTHORIZED SIGNATORY';
    const signatoryTitle = String(data.signatory_title || '').trim() || assocName;
    setTxt('myIdAssocName', assocName.toUpperCase());
    setTxt('myIdSignatoryName', signatoryName.toUpperCase());
    setTxt('myIdSignatoryTitle', signatoryTitle.toUpperCase());

    const detailsNotice = document.getElementById('myAlumniIdDetailsNotice');
    if (detailsNotice) {
        const missingIdFields = !String(data.birthdate || '').trim()
            || !String(data.emergency_contact_name || '').trim()
            || !String(data.emergency_contact_number || '').trim();
        detailsNotice.hidden = !missingIdFields;
        detailsNotice.style.display = missingIdFields ? 'flex' : 'none';
    }
}

function closeMyAlumniDigitalIdModal() {
    const modal = document.getElementById('myAlumniDigitalIdModal');
    if (modal) {
        modal.hidden = true;
    }
    document.body.style.overflow = '';
}

document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') {
        const modal = document.getElementById('myAlumniDigitalIdModal');
        if (modal && !modal.hidden) {
            closeMyAlumniDigitalIdModal();
        }
    }
});

function closeSidebarMenu() {
    const shell = document.querySelector('.alumni-shell');
    const menuToggle = document.getElementById('menuToggleButton');
    if (!shell || !menuToggle) return;

    shell.classList.remove('menu-open');
    menuToggle.setAttribute('aria-expanded', 'false');
    document.body.classList.remove('alumni-nav-open');
}

function setupSidebarMenu() {
    const shell = document.querySelector('.alumni-shell');
    const menuToggle = document.getElementById('menuToggleButton');
    const sidebar = document.getElementById('alumniSidebar');
    const overlay = document.getElementById('alumniSidebarOverlay');
    const closeBtn = document.getElementById('alumniSidebarCloseBtn');
    const collapseBtn = document.getElementById('alumniSidebarCollapseBtn');

    if (collapseBtn && collapseBtn.dataset.bound !== 'true') {
        const syncCollapseUi = () => {
            const isCollapsed = document.documentElement.classList.contains('alumni-sidebar-collapsed');
            collapseBtn.setAttribute('aria-pressed', isCollapsed ? 'true' : 'false');
            collapseBtn.title = isCollapsed ? 'Expand sidebar' : 'Collapse sidebar';
            collapseBtn.setAttribute('aria-label', isCollapsed ? 'Expand sidebar' : 'Collapse sidebar');
            const icon = collapseBtn.querySelector('i');
            if (icon) {
                icon.className = isCollapsed ? 'fas fa-angles-right' : 'fas fa-angles-left';
            }
        };
        syncCollapseUi();
        collapseBtn.addEventListener('click', (event) => {
            event.stopPropagation();
            document.documentElement.classList.remove('alumni-sidebar-preload');
            const next = !document.documentElement.classList.contains('alumni-sidebar-collapsed');
            document.documentElement.classList.toggle('alumni-sidebar-collapsed', next);
            try {
                localStorage.setItem('alumniSidebarCollapsed', next ? 'true' : 'false');
            } catch (_) {}
            syncCollapseUi();
        });
        collapseBtn.dataset.bound = 'true';
    }

    // Hydrate cached survey notification dot immediately to avoid sidebar badge flicker
    if (window.AppCache) {
        const cachedBadge = window.AppCache.getPeekForRole('alumni', 'pending_surveys_badge');
        if (cachedBadge && typeof cachedBadge.count === 'number') {
            updateSurveyMenuNotification(cachedBadge.count > 0, cachedBadge.count);
        }
    }

    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            document.documentElement.classList.remove('alumni-sidebar-preload');
        });
    });

    if (!shell || !menuToggle || !sidebar || !overlay) return;
    if (menuToggle.dataset.bound === 'true') return;

    const syncState = (isOpen) => {
        shell.classList.toggle('menu-open', isOpen);
        menuToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        document.body.classList.toggle('alumni-nav-open', isOpen);
    };

    menuToggle.addEventListener('click', (event) => {
        event.stopPropagation();
        syncState(!shell.classList.contains('menu-open'));
    });

    if (closeBtn) {
        closeBtn.addEventListener('click', (event) => {
            event.stopPropagation();
            syncState(false);
        });
    }

    overlay.addEventListener('click', () => {
        syncState(false);
    });

    sidebar.querySelectorAll('.alumni-menu-item, .alumni-sidebar-logout-btn').forEach((item) => {
        item.addEventListener('click', () => {
            syncState(false);
        });
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            syncState(false);
        }
    });

    window.addEventListener('resize', () => {
        if (window.innerWidth > 860 && shell.classList.contains('menu-open')) {
            syncState(false);
        }
    });

    menuToggle.dataset.bound = 'true';
}

function setupProfileDropdown() {
    const menus = document.querySelectorAll('[data-profile-menu]');
    if (menus.length === 0) return;

    const closeMenus = () => {
        menus.forEach((menu) => {
            const trigger = menu.querySelector('[data-profile-trigger]');
            const dropdown = menu.querySelector('[data-profile-dropdown]');
            if (!trigger || !dropdown) return;

            dropdown.classList.remove('open');
            trigger.setAttribute('aria-expanded', 'false');
        });
    };

    menus.forEach((menu) => {
        const trigger = menu.querySelector('[data-profile-trigger]');
        const dropdown = menu.querySelector('[data-profile-dropdown]');
        if (!trigger || !dropdown || trigger.dataset.bound === 'true') return;

        trigger.addEventListener('click', (event) => {
            event.stopPropagation();
            closeSidebarMenu();

            const willOpen = !dropdown.classList.contains('open');
            closeMenus();
            dropdown.classList.toggle('open', willOpen);
            trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
        });

        dropdown.addEventListener('click', (event) => {
            event.stopPropagation();
        });

        trigger.dataset.bound = 'true';
    });

    if (document.body.dataset.profileMenusBound !== 'true') {
        document.addEventListener('click', closeMenus);
        document.body.dataset.profileMenusBound = 'true';
    }
}

function escapeHtml(value) {
    return String(value ?? '')
        .replaceAll('&', '&amp;')
        .replaceAll('<', '&lt;')
        .replaceAll('>', '&gt;')
        .replaceAll('"', '&quot;')
        .replaceAll("'", '&#039;');
}

function formatDateTime(isoString) {
    if (!isoString) return '';
    let date = (window.TimeAgo && typeof window.TimeAgo.parse === 'function')
        ? window.TimeAgo.parse(isoString)
        : null;
    if (!date) {
        let str = String(isoString).trim();
        if (/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}/.test(str)) {
            str = str.replace(/\s+/, 'T');
        }
        if (/[+-]\d{2}$/.test(str)) {
            str += ':00';
        }
        if (!/(Z|[+-]\d{2}:\d{2})$/i.test(str)) {
            str += 'Z';
        }
        date = new Date(str);
    }
    if (!date || Number.isNaN(date.getTime())) {
        return escapeHtml(isoString);
    }

    return date.toLocaleString('en-PH', {
        timeZone: 'Asia/Manila',
        year: 'numeric',
        month: 'long',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        hour12: true,
    });
}

function formatRelativeLabel(isoString) {
    const date = new Date(isoString);
    if (Number.isNaN(date.getTime())) {
        return 'Schedule to be announced';
    }

    const today = new Date();
    today.setHours(0, 0, 0, 0);

    const compare = new Date(date);
    compare.setHours(0, 0, 0, 0);

    const diffDays = Math.round((compare.getTime() - today.getTime()) / 86400000);
    if (diffDays === 0) return 'Today';
    if (diffDays === 1) return 'Tomorrow';
    if (diffDays > 1) return `In ${diffDays} days`;
    if (diffDays === -1) return 'Yesterday';
    return `${Math.abs(diffDays)} days ago`;
}

function formatTimeAgo(isoString) {
    if (window.TimeAgo) {
        return window.TimeAgo.format(isoString) || 'Just now';
    }
    const date = new Date(isoString);
    if (Number.isNaN(date.getTime())) {
        return 'Just now';
    }

    const diffMs = Date.now() - date.getTime();
    const minute = 60000;
    const hour = 3600000;
    const day = 86400000;

    if (diffMs < minute) return 'Just now';
    if (diffMs < hour) return `${Math.max(1, Math.floor(diffMs / minute))} minutes ago`;
    if (diffMs < day) return `${Math.max(1, Math.floor(diffMs / hour))} hours ago`;
    if (diffMs < day * 7) return `${Math.max(1, Math.floor(diffMs / day))} days ago`;
    return formatDateTime(isoString);
}

async function loadEventsData(forceRefresh = false) {
    const cache = window.AppCache;
    const fetcher = async () => {
        const result = await fetchJson(getEventsUrl());
        return Array.isArray(result.data) ? result.data : [];
    };
    return cache ? cache.getOrFetch('events', fetcher, { ttlMs: 2 * 60 * 1000, forceRefresh }) : fetcher();
}

async function loadEventStatistics(forceRefresh = false) {
    const cache = window.AppCache;
    const fetcher = async () => {
        const result = await fetchJson(getStatisticsUrl());
        return result.data || { total: 0, upcoming: 0, past: 0 };
    };
    return cache ? cache.getOrFetch('event_stats', fetcher, { ttlMs: 2 * 60 * 1000, forceRefresh }) : fetcher();
}

async function loadNewsData(forceRefresh = false) {
    const cache = window.AppCache;
    const fetcher = async () => {
        const result = await fetchJson(getNewsUrl());
        return Array.isArray(result.news) ? result.news : [];
    };
    return cache ? cache.getOrFetch('news', fetcher, { ttlMs: 2 * 60 * 1000, forceRefresh }) : fetcher();
}

async function loadSurveyState(forceRefresh = false) {
    const cache = window.AppCache;
    const fetcher = async () => {
        const result = await fetchJson(getSurveyListUrl());
        return Array.isArray(result.data) ? result.data : [];
    };
    return cache ? cache.getOrFetch('surveys', fetcher, { ttlMs: 60 * 1000, forceRefresh }) : fetcher();
}

/* ==========================================================================
   Survey Notification Feature
   Tracks open surveys and keeps notification active on menu button until
   the survey is answered or closed.
   ========================================================================== */

function getPendingUnansweredSurveys(surveys) {
    if (!Array.isArray(surveys) || surveys.length === 0) return [];
    return surveys.filter((survey) => {
        // Exclude if already responded to by this alumni
        if (Boolean(survey.alreadyResponded)) return false;
        // Exclude if explicitly closed or not accepting responses
        if (survey.isAcceptingResponses === false) return false;
        if (String(survey.status || '').toLowerCase() === 'closed') return false;
        return true;
    });
}

function updateSurveyMenuNotification(hasPending, count = 0) {
    const menuToggle = document.getElementById('menuToggleButton');
    const surveyMenuItems = document.querySelectorAll('.alumni-menu-item[href*="Surveys.html"], [data-nav-survey]');

    const label = count > 0 ? `Survey awaiting your response (${count})` : 'Survey awaiting your response';

    // 1. Mobile topbar hamburger menu button
    if (menuToggle) {
        let dot = menuToggle.querySelector('.alumni-menu-dot');
        if (!dot) {
            dot = document.createElement('span');
            dot.className = 'alumni-menu-dot';
            dot.id = 'menuToggleNotificationDot';
            dot.setAttribute('aria-hidden', 'true');
            menuToggle.appendChild(dot);
        }
        if (hasPending) {
            dot.classList.add('is-active');
            dot.setAttribute('title', label);
            dot.setAttribute('aria-label', label);
        } else {
            dot.classList.remove('is-active');
            dot.removeAttribute('title');
            dot.removeAttribute('aria-label');
        }
    }

    // 2. Sidebar / Top navbar Survey menu item
    surveyMenuItems.forEach((item) => {
        let dot = item.querySelector('.alumni-menu-dot');
        if (!dot) {
            dot = document.createElement('span');
            dot.className = 'alumni-menu-dot';
            dot.setAttribute('aria-hidden', 'true');
            item.appendChild(dot);
        }
        if (hasPending) {
            dot.classList.add('is-active');
            dot.setAttribute('title', label);
            dot.setAttribute('aria-label', label);
        } else {
            dot.classList.remove('is-active');
            dot.removeAttribute('title');
            dot.removeAttribute('aria-label');
        }
    });
}

let isPollingSurveys = false;

async function pollSurveyNotifications() {
    if (!currentAlumniUser || isPollingSurveys) return;
    isPollingSurveys = true;

    try {
        const surveys = await loadSurveyState();
        const prevIds = Array.isArray(currentSurveys) ? currentSurveys.map((s) => Number(s.id)) : [];
        const currentIds = surveys.map((s) => Number(s.id));
        currentSurveys = surveys;

        const pending = getPendingUnansweredSurveys(surveys);
        updateSurveyMenuNotification(pending.length > 0, pending.length);

        const isSurveysPage = Boolean(document.getElementById('alumniSurveysGrid'));
        if (isSurveysPage) {
            const hasChanged = currentIds.some((id) => !prevIds.includes(id)) || currentIds.length !== prevIds.length;
            if (hasChanged && prevIds.length > 0) {
                renderSurveyCards('alumniSurveysGrid', surveys);
            }
        } else {
            const mainSurveyPreview = document.getElementById('mainSurveyPreview');
            const hasChanged = currentIds.some((id) => !prevIds.includes(id)) || currentIds.length !== prevIds.length;
            if (mainSurveyPreview && hasChanged) {
                renderSurveyCards('mainSurveyPreview', surveys, 2);
            }
        }

        if (document.getElementById('widgetSurveyReminder')) {
            renderSurveyReminderWidget(surveys);
        }
    } catch {
        // Ignore background polling errors
    } finally {
        isPollingSurveys = false;
    }
}

function createEmptyState(icon, title, description) {
    return `
        <div class="empty-state">
            <i class="fas ${icon}"></i>
            <h4>${escapeHtml(title)}</h4>
            <p>${escapeHtml(description)}</p>
        </div>
    `;
}

function renderEventCards(targetId, events, limit = null) {
    const container = document.getElementById(targetId);
    if (!container) return;

    const list = limit ? events.slice(0, limit) : events;
    if (list.length === 0) {
        container.innerHTML = createEmptyState('fa-calendar-xmark', 'No events yet', 'Staff has not posted any events at the moment.');
        return;
    }

    container.innerHTML = list.map((event) => {
        const iso = event.datetime || (event.date && event.time ? `${event.date}T${event.time}` : event.date);
        const date = new Date(iso);
        const month = Number.isNaN(date.getTime())
            ? 'TBD'
            : date.toLocaleDateString('en-PH', { month: 'short' });
        const day = Number.isNaN(date.getTime())
            ? '--'
            : date.toLocaleDateString('en-PH', { day: '2-digit' });

        const postedAtHtml = event.created_at && window.TimeAgo
            ? `<div><i class="fas fa-clock"></i>${window.TimeAgo.render(event.created_at, { prefix: 'Posted ' })}</div>`
            : '';

        return `
            <article class="event-card">
                <div class="event-head">
                    <div class="event-date-box">
                        <span>${escapeHtml(month)}</span>
                        <strong>${escapeHtml(day)}</strong>
                    </div>
                    <span class="event-pill">${escapeHtml(event.status || 'Upcoming')}</span>
                </div>
                <div>
                    <h4>${escapeHtml(event.name || 'Untitled Event')}</h4>
                    <p class="section-note">${escapeHtml(formatRelativeLabel(iso))}</p>
                </div>
                <div class="event-meta">
                    <div><i class="fas fa-calendar-day"></i><span>${escapeHtml(formatDateTime(iso))}</span></div>
                    <div><i class="fas fa-map-marker-alt"></i><span>${escapeHtml(event.location || 'Location to follow')}</span></div>
                    ${postedAtHtml}
                </div>
            </article>
        `;
    }).join('');
}

/* ==========================================================================
   Smart Category Detection & Community Toast
   ========================================================================== */

function getPostCategory(item) {
    const text = ((item.title || '') + ' ' + (item.content || '') + ' ' + (item.description || '')).toLowerCase();
    if (text.includes('hiring') || text.includes('job') || text.includes('career') || text.includes('intern') || text.includes('vacancy') || text.includes('salary') || text.includes('developer') || text.includes('engineer')) {
        return { slug: 'career', label: 'Career & Jobs', icon: 'fa-briefcase' };
    }
    if (text.includes('spotlight') || text.includes('award') || text.includes('honor') || text.includes('achieve') || text.includes('featured') || text.includes('mentor') || text.includes('alumni story')) {
        return { slug: 'spotlight', label: 'Alumni Spotlight', icon: 'fa-star' };
    }
    if (text.includes('event') || text.includes('homecoming') || text.includes('reunion') || text.includes('gathering') || text.includes('notice') || text.includes('advisory') || text.includes('urgent') || text.includes('announcement') || text.includes('memo')) {
        return { slug: 'announcement', label: 'Announcement', icon: 'fa-bullhorn' };
    }
    if (item.category && item.category !== 'campus news' && item.category !== 'general') {
        const c = String(item.category).toLowerCase();
        if (c.includes('career') || c.includes('job') || c.includes('hiring')) return { slug: 'career', label: 'Career & Jobs', icon: 'fa-briefcase' };
        if (c.includes('spotlight')) return { slug: 'spotlight', label: 'Alumni Spotlight', icon: 'fa-star' };
        if (c.includes('announce')) return { slug: 'announcement', label: 'Announcement', icon: 'fa-bullhorn' };
    }
    return { slug: 'campus', label: 'Campus News', icon: 'fa-university' };
}

function showAlumniToast(message, type = 'info') {
    let toast = document.getElementById('alumniToast');
    if (!toast) {
        toast = document.createElement('div');
        toast.id = 'alumniToast';
        document.body.appendChild(toast);
    }
    const kind = type === 'error' ? 'is-error' : (type === 'success' ? 'is-success' : '');
    toast.className = 'alumni-toast' + (kind ? ' ' + kind : '');
    toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
    toast.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');
    const iconCls = type === 'error'
        ? 'fa-circle-exclamation'
        : (type === 'success' ? 'fa-circle-check' : 'fa-circle-info');
    toast.innerHTML = `<i class="fas ${iconCls}" aria-hidden="true"></i><span>${escapeHtml(message)}</span>`;
    // Always append to body so toast renders above modals, headers, sidebars, and cards
    document.body.appendChild(toast);
    requestAnimationFrame(() => toast.classList.add('show'));
    clearTimeout(toast._timeout);
    toast._timeout = setTimeout(() => {
        toast.classList.remove('show');
    }, type === 'error' ? 5000 : 3200);
}

function setupImageLightbox() {
    const modal = document.getElementById('feedLightboxModal');
    const img = document.getElementById('lightboxImg');
    const caption = document.getElementById('lightboxCaption');
    const closeBtn = document.getElementById('lightboxClose');
    const overlay = document.getElementById('lightboxOverlay');

    if (!modal || !img) return;

    window.openFeedLightbox = function (src, alt) {
        img.src = src;
        img.alt = alt || 'Enlarged photo';
        if (caption) caption.textContent = alt || '';
        modal.classList.add('open');
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    };

    function closeLightbox() {
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
        setTimeout(() => { if (!modal.classList.contains('open')) img.src = ''; }, 250);
    }

    if (closeBtn) closeBtn.onclick = closeLightbox;
    if (overlay) overlay.onclick = closeLightbox;
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modal.classList.contains('open')) {
            closeLightbox();
        }
    });
}

function formatNewsAuthorRole(rawRole) {
    const clean = String(rawRole || 'staff').trim().toLowerCase().replace(/[\s\-]+/g, '_');
    const map = {
        head_admin: { label: 'Head Admin', cls: 'is-head-admin', icon: 'fa-shield-halved' },
        coordinator: { label: 'Coordinator', cls: 'is-coordinator', icon: 'fa-user-tie' },
        department_staff: { label: 'Department Staff', cls: 'is-staff', icon: 'fa-building-user' },
        developer: { label: 'System Admin', cls: 'is-dev', icon: 'fa-code' },
        system_admin: { label: 'System Admin', cls: 'is-dev', icon: 'fa-code' },
        admin: { label: 'Administrator', cls: 'is-head-admin', icon: 'fa-shield-halved' },
        staff: { label: 'Alumni Office', cls: 'is-staff', icon: 'fa-university' },
    };
    if (map[clean]) return map[clean];
    const titled = String(rawRole || 'Alumni Office')
        .replaceAll('_', ' ')
        .replace(/\b\w/g, (c) => c.toUpperCase());
    return { label: titled, cls: 'is-staff', icon: 'fa-university' };
}

function getNewsAuthorInitials(name) {
    const parts = String(name || 'AO').trim().split(/\s+/).filter(Boolean);
    if (parts.length >= 2) return (parts[0][0] + parts[parts.length - 1][0]).toUpperCase();
    return (parts[0] || 'AO').slice(0, 2).toUpperCase();
}

function ensureAlumniNewsDetailModal() {
    let modal = document.getElementById('alumniNewsDetailModal');
    if (modal) return modal;

    modal = document.createElement('div');
    modal.id = 'alumniNewsDetailModal';
    modal.className = 'alumni-news-modal-backdrop';
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.setAttribute('aria-labelledby', 'alumniNewsModalTitle');
    modal.hidden = true;
    modal.innerHTML = `
        <div class="alumni-news-modal-dialog" onclick="event.stopPropagation()">
            <div class="alumni-news-modal-topbar">
                <div class="alumni-news-modal-badges" id="alumniNewsModalBadges"></div>
                <button type="button" class="alumni-news-modal-close" onclick="closeAlumniNewsDetailModal()" aria-label="Close post details">
                    <i class="fas fa-times" aria-hidden="true"></i>
                </button>
            </div>
            <div class="alumni-news-modal-body" id="alumniNewsModalBody"></div>
            <div class="alumni-news-modal-footer" id="alumniNewsModalFooter"></div>
        </div>
    `;
    modal.addEventListener('click', () => closeAlumniNewsDetailModal());
    document.body.appendChild(modal);

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && !modal.hidden) {
            closeAlumniNewsDetailModal();
        }
    });
    return modal;
}

function openAlumniNewsDetailModal(postId) {
    const post = (Array.isArray(allFeedPosts) ? allFeedPosts : []).find((p) => String(p.id) === String(postId));
    if (!post) return;

    const modal = ensureAlumniNewsDetailModal();
    const badgesEl = document.getElementById('alumniNewsModalBadges');
    const bodyEl = document.getElementById('alumniNewsModalBody');
    const footerEl = document.getElementById('alumniNewsModalFooter');

    const cat = getPostCategory(post);
    const authorName = String(post.author || 'USTP Alumni Office').trim() || 'USTP Alumni Office';
    const roleMeta = formatNewsAuthorRole(post.author_role);
    const initials = getNewsAuthorInitials(authorName);
    const bodyText = String(post.content || post.description || post.title || 'No additional description provided.').trim();
    const campusName = String(post.campus || '').trim();
    const linkUrl = String(post.link_url || '').trim();
    const relTime = window.TimeAgo
        ? window.TimeAgo.render(post.created_at || '', { prefix: 'Posted ' })
        : escapeHtml(formatTimeAgo(post.created_at || ''));
    const exactTime = formatDateTime(post.created_at || '');

    if (badgesEl) {
        badgesEl.innerHTML = `
            <span class="post-category-tag ${cat.slug}" style="margin-left:0;">
                <i class="fas ${cat.icon}" aria-hidden="true"></i> ${escapeHtml(cat.label)}
            </span>
            <span class="alumni-news-modal-reltime">${relTime}</span>
        `;
    }

    if (bodyEl) {
        const metaLines = [
            campusName ? `<p class="alumni-news-meta-line"><i class="fas fa-university" aria-hidden="true"></i> <span>Campus:</span> <strong>${escapeHtml(campusName)}</strong></p>` : '',
            exactTime ? `<p class="alumni-news-meta-line"><i class="fas fa-calendar-day" aria-hidden="true"></i> <span>Published:</span> <strong>${escapeHtml(exactTime)}</strong></p>` : '',
            `<p class="alumni-news-meta-line"><i class="fas fa-tag" aria-hidden="true"></i> <span>Category:</span> <strong>${escapeHtml(cat.label)}</strong></p>`,
        ].filter(Boolean).join('');

        bodyEl.innerHTML = `
            <h2 id="alumniNewsModalTitle" class="alumni-news-modal-title">${escapeHtml(post.title || 'Update')}</h2>

            <div class="alumni-news-modal-author">
                <span class="news-author-avatar ${roleMeta.cls}" aria-hidden="true">${escapeHtml(initials)}</span>
                <div class="alumni-news-modal-author-copy">
                    <strong>${escapeHtml(authorName)}</strong>
                    <span class="news-role-pill ${roleMeta.cls}">
                        <i class="fas ${roleMeta.icon}" aria-hidden="true"></i> ${escapeHtml(roleMeta.label)}
                    </span>
                </div>
            </div>

            <div class="alumni-news-modal-meta-text">
                ${metaLines}
            </div>

            ${(() => {
                const modalImgs = window.NewsPhotoGallery
                    ? window.NewsPhotoGallery.getPostImages(post)
                    : (post.image_url ? [post.image_url] : []);
                if (!modalImgs.length) return '';
                if (window.NewsPhotoGallery) {
                    return `<div class="alumni-news-modal-gallery">${window.NewsPhotoGallery.renderGrid(modalImgs, post.title || 'News image')}</div>`;
                }
                return `
                    <div class="alumni-news-modal-cover" data-alumni-action="open-feed-lightbox" data-lightbox-src="${escapeHtml(modalImgs[0])}" data-lightbox-title="${escapeHtml(post.title || '')}">
                        <img src="${escapeHtml(modalImgs[0])}" alt="${escapeHtml(post.title || 'News image')}">
                        <span class="news-media-zoom-hint" aria-hidden="true"><i class="fas fa-expand"></i></span>
                    </div>
                `;
            })()}

            <div class="alumni-news-modal-content-block">
                <div class="alumni-news-modal-section-label">Post Details</div>
                <p class="alumni-news-modal-text">${escapeHtml(bodyText)}</p>
            </div>

            ${linkUrl ? `
                <div class="alumni-news-modal-link-box">
                    <div class="alumni-news-modal-link-info">
                        <small><i class="fas fa-link" aria-hidden="true"></i> Attached Link</small>
                        <a href="${escapeHtml(linkUrl)}" target="_blank" rel="noopener noreferrer">${escapeHtml(linkUrl)}</a>
                    </div>
                    <a href="${escapeHtml(linkUrl)}" target="_blank" rel="noopener noreferrer" class="news-external-link">
                        <span>Visit Link</span>
                        <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i>
                    </a>
                </div>
            ` : ''}
        `;
    }

    if (footerEl) {
        footerEl.innerHTML = `
            <button type="button" class="alumni-event-modal-btn" onclick="closeAlumniNewsDetailModal()">Close</button>
            ${linkUrl ? `
                <a href="${escapeHtml(linkUrl)}" target="_blank" rel="noopener noreferrer" class="news-external-link">
                    <span>Open Link</span>
                    <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i>
                </a>
            ` : ''}
        `;
    }

    modal.hidden = false;
    document.body.style.overflow = 'hidden';
}

function closeAlumniNewsDetailModal() {
    const modal = document.getElementById('alumniNewsDetailModal');
    if (!modal) return;
    modal.hidden = true;
    document.body.style.overflow = '';
}

window.openAlumniNewsDetailModal = openAlumniNewsDetailModal;
window.closeAlumniNewsDetailModal = closeAlumniNewsDetailModal;

function toggleNewsPostExpand(postId, btn) {
    const copyEl = document.getElementById(`news-copy-${postId}`);
    if (!copyEl) return;
    const expanded = copyEl.classList.toggle('is-expanded');
    if (btn) {
        btn.innerHTML = expanded
            ? '<span>Show less</span> <i class="fas fa-chevron-up" aria-hidden="true"></i>'
            : '<span>Read more</span> <i class="fas fa-chevron-down" aria-hidden="true"></i>';
    }
}
window.toggleNewsPostExpand = toggleNewsPostExpand;

function buildNewsArticleCardHtml(item) {
    const cat = getPostCategory(item);
    const authorName = String(item.author || 'USTP Alumni Office').trim() || 'USTP Alumni Office';
    const roleMeta = formatNewsAuthorRole(item.author_role);
    const initials = getNewsAuthorInitials(authorName);
    const bodyText = String(item.content || item.description || item.title || 'New campus update available.').trim();
    const isLong = bodyText.length > 260;
    const galleryImages = window.NewsPhotoGallery
        ? window.NewsPhotoGallery.getPostImages(item)
        : (item.image_url ? [item.image_url] : []);
    const hasMedia = galleryImages.length > 0;
    const relTime = window.TimeAgo
        ? window.TimeAgo.render(item.created_at || '', { prefix: 'Posted ' })
        : escapeHtml(formatTimeAgo(item.created_at || ''));
    const exactTime = formatDateTime(item.created_at || '');

    return `
        <article class="news-article-card no-media" id="post-${item.id}" data-news-id="${Number(item.id || 0)}" role="button" tabindex="0"
                 onclick="openAlumniNewsDetailModal(${item.id})"
                 onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openAlumniNewsDetailModal(${item.id});}">
            <!-- Header: Author Name + Role/Time (Left) & Category Badge (Right; icon-only on mobile) -->
            <header class="news-article-header">
                <div class="news-author-block">
                    <span class="news-author-avatar ${roleMeta.cls}" aria-hidden="true">${escapeHtml(initials)}</span>
                    <div class="news-author-info">
                        <div class="news-author-line">
                            <strong class="news-author-name">${escapeHtml(authorName)}</strong>
                            <span class="news-role-pill news-role-pill--desktop ${roleMeta.cls}">
                                <i class="fas ${roleMeta.icon}" aria-hidden="true"></i>
                                ${escapeHtml(roleMeta.label)}
                            </span>
                        </div>
                        <div class="news-time-line">
                            <span class="news-role-pill news-role-pill--mobile news-role-pill--sm ${roleMeta.cls}">${escapeHtml(roleMeta.label)}</span>
                            <span class="news-time-sep news-mobile-sep" aria-hidden="true">&middot;</span>
                            <span class="news-rel-time">${relTime}</span>
                            ${exactTime ? `<span class="news-time-sep news-desktop-exact" aria-hidden="true">&middot;</span><span class="news-exact-time news-desktop-exact">${escapeHtml(exactTime)}</span>` : ''}
                        </div>
                    </div>
                </div>
                <div class="news-header-right">
                    <span class="post-category-tag ${cat.slug}" title="${escapeHtml(cat.label)}" aria-label="${escapeHtml(cat.label)}">
                        <i class="fas ${cat.icon}" aria-hidden="true"></i>
                        <span class="post-category-label">${escapeHtml(cat.label)}</span>
                    </span>
                </div>
            </header>

            <!-- Main Content Grid (Full-width Facebook Post Flow on Laptop & Mobile) -->
            <div class="news-article-main">
                <div class="news-article-content">
                    <h2 class="news-article-title">${escapeHtml(item.title || 'Update')}</h2>
                    <p class="news-article-copy ${isLong ? 'is-clamped' : ''}" id="news-copy-${item.id}">${escapeHtml(bodyText)}</p>

                    ${hasMedia && window.NewsPhotoGallery ? window.NewsPhotoGallery.renderGrid(galleryImages, item.title || 'News image') : ''}

                    ${item.link_url ? `
                        <footer class="news-article-footer">
                            <a class="news-external-link" href="${escapeHtml(item.link_url)}" target="_blank" rel="noopener noreferrer" onclick="event.stopPropagation()">
                                <span>Open Link</span>
                                <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i>
                            </a>
                        </footer>
                    ` : ''}
                </div>
            </div>
        </article>
        `;
}

function renderNewsCards(targetId, newsItems, limit = null) {
    const container = document.getElementById(targetId);
    if (!container) return;

    const list = limit ? newsItems.slice(0, limit) : newsItems;

    if (allFeedPosts.length === 0) {
        container.innerHTML = `
            <div class="news-empty-card">
                <div class="news-empty-icon"><i class="fas fa-newspaper" aria-hidden="true"></i></div>
                <h3>No news posts published yet</h3>
                <p>Official campus notices and alumni updates will appear here once published.</p>
            </div>
        `;
        return;
    }

    if (list.length === 0) {
        container.innerHTML = `
            <div class="news-empty-card">
                <div class="news-empty-icon is-warn"><i class="fas fa-bullhorn" aria-hidden="true"></i></div>
                <h3>No posts match your filter</h3>
                <p>Try selecting "All Posts" to view all published campus news and announcements.</p>
            </div>
        `;
        return;
    }

    container.innerHTML = list.map((item) => buildNewsArticleCardHtml(item)).join('');
}

/* ==========================================================================
   News Feed Interactive Controls, Category Filtering & Server-Side Lazy Loading
   (Exclusively for Alumni Dashboard / News Page: Main.html)
   ========================================================================== */

let allFeedPosts = [];
let activeFeedCategory = 'all';
let feedSearchQuery = '';

const alumniNewsLazyState = {
    pageSize: 5,
    nextCursor: null,
    hasMore: false,
    totalCount: null,
    isLoading: false,
    hasError: false,
    loadedIds: new Set(),
    observer: null,
};

function isAlumniNewsLazyPage() {
    return Boolean(
        document.body
        && document.body.classList.contains('alumni-news-page')
        && document.getElementById('alumniNewsGrid')
    );
}

async function fetchAlumniNewsPage({ limit = 5, cursor = null } = {}) {
    const url = new URL(getNewsUrl(), window.location.href);
    url.searchParams.set('limit', String(limit));
    if (cursor && cursor.created_at && cursor.id) {
        url.searchParams.set('cursor_created_at', String(cursor.created_at));
        url.searchParams.set('cursor_id', String(cursor.id));
    }
    const result = await fetchJson(url.toString());
    return {
        news: Array.isArray(result.news) ? result.news : [],
        pagination: result.pagination || {
            limit,
            has_more: false,
            next_cursor: null,
            total_count: Array.isArray(result.news) ? result.news.length : 0,
        },
    };
}

function doesFeedPostMatchActiveFilters(post) {
    if (activeFeedCategory && activeFeedCategory !== 'all') {
        const cat = getPostCategory(post);
        if (cat.slug !== activeFeedCategory) return false;
    }
    if (feedSearchQuery) {
        const title = (post.title || '').toLowerCase();
        const content = (post.content || post.description || '').toLowerCase();
        const author = (post.author || '').toLowerCase();
        if (!title.includes(feedSearchQuery) && !content.includes(feedSearchQuery) && !author.includes(feedSearchQuery)) {
            return false;
        }
    }
    return true;
}

function buildNewsSkeletonPlaceholders(count = 2) {
    return Array.from({ length: count }).map(() => `
        <article class="news-article-card news-lazy-skeleton-card" aria-hidden="true">
            <div class="news-lazy-sk-head">
                <span class="news-lazy-sk-avatar"></span>
                <div class="news-lazy-sk-meta">
                    <span class="news-lazy-sk-line is-w40"></span>
                    <span class="news-lazy-sk-line is-w25 is-sm"></span>
                </div>
                <span class="news-lazy-sk-pill"></span>
            </div>
            <div class="news-lazy-sk-body">
                <span class="news-lazy-sk-line is-w70 is-lg"></span>
                <span class="news-lazy-sk-line is-w100"></span>
                <span class="news-lazy-sk-line is-w85"></span>
                <div class="news-lazy-sk-media"></div>
            </div>
        </article>
    `).join('');
}

function renderAlumniNewsLazyStatus() {
    const statusEl = document.getElementById('alumniNewsLazyStatus');
    if (!statusEl) return;

    if (alumniNewsLazyState.isLoading) {
        statusEl.innerHTML = buildNewsSkeletonPlaceholders(2);
        return;
    }

    if (alumniNewsLazyState.hasError) {
        statusEl.innerHTML = `
            <div class="news-lazy-error" role="alert">
                <div class="news-lazy-error-copy">
                    <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
                    <span>Unable to load more news posts. Please check your connection and try again.</span>
                </div>
                <button type="button" class="news-lazy-retry-btn" onclick="retryLoadMoreAlumniNews()">
                    <i class="fas fa-rotate-right" aria-hidden="true"></i>
                    <span>Retry</span>
                </button>
            </div>
        `;
        return;
    }

    if (!alumniNewsLazyState.hasMore && allFeedPosts.length > 0) {
        statusEl.innerHTML = `
            <div class="news-lazy-end">
                <span class="news-lazy-end-line"></span>
                <span class="news-lazy-end-label">
                    <i class="fas fa-circle-check" aria-hidden="true"></i>
                    You're all caught up &middot; Showing all ${allFeedPosts.length} news post${allFeedPosts.length === 1 ? '' : 's'}
                </span>
                <span class="news-lazy-end-line"></span>
            </div>
        `;
        return;
    }

    statusEl.innerHTML = '';
}

function teardownAlumniNewsObserver() {
    if (alumniNewsLazyState.observer) {
        alumniNewsLazyState.observer.disconnect();
        alumniNewsLazyState.observer = null;
    }
}

function setupAlumniNewsInfiniteScroll() {
    if (!isAlumniNewsLazyPage()) return;
    teardownAlumniNewsObserver();

    const sentinel = document.getElementById('alumniNewsLoadSentinel');
    if (!sentinel || !alumniNewsLazyState.hasMore) return;

    if (typeof IntersectionObserver !== 'function') {
        return;
    }

    alumniNewsLazyState.observer = new IntersectionObserver((entries) => {
        const isIntersecting = entries.some((entry) => entry.isIntersecting);
        if (isIntersecting && alumniNewsLazyState.hasMore && !alumniNewsLazyState.isLoading && !alumniNewsLazyState.hasError) {
            void loadNextAlumniNewsPage();
        }
    }, {
        root: null,
        rootMargin: '240px 0px',
        threshold: 0.01,
    });

    alumniNewsLazyState.observer.observe(sentinel);
}

async function loadNextAlumniNewsPage() {
    if (!isAlumniNewsLazyPage()) return;
    if (alumniNewsLazyState.isLoading || !alumniNewsLazyState.hasMore || !alumniNewsLazyState.nextCursor) {
        return;
    }

    alumniNewsLazyState.isLoading = true;
    alumniNewsLazyState.hasError = false;
    renderAlumniNewsLazyStatus();

    try {
        const { news: incoming, pagination } = await fetchAlumniNewsPage({
            limit: alumniNewsLazyState.pageSize,
            cursor: alumniNewsLazyState.nextCursor,
        });

        const freshPosts = [];
        incoming.forEach((post) => {
            const pid = Number(post.id || 0);
            if (pid > 0 && alumniNewsLazyState.loadedIds.has(pid)) {
                return;
            }
            if (pid > 0) alumniNewsLazyState.loadedIds.add(pid);
            allFeedPosts.push(post);
            freshPosts.push(post);
        });

        alumniNewsLazyState.hasMore = Boolean(pagination?.has_more && pagination?.next_cursor);
        alumniNewsLazyState.nextCursor = pagination?.next_cursor || null;

        // Append ONLY the newly fetched matching cards directly (preserves existing DOM & scroll position)
        const container = document.getElementById('alumniNewsGrid');
        if (container && freshPosts.length > 0) {
            const matchingFresh = freshPosts.filter(doesFeedPostMatchActiveFilters);
            if (matchingFresh.length > 0) {
                const emptyCard = container.querySelector('.news-empty-card');
                if (emptyCard) {
                    container.innerHTML = matchingFresh.map((item) => buildNewsArticleCardHtml(item)).join('');
                } else {
                    container.insertAdjacentHTML('beforeend', matchingFresh.map((item) => buildNewsArticleCardHtml(item)).join(''));
                }
            }
        }

        const countBadge = document.getElementById('feedCountAll');
        if (countBadge) {
            const displayCount = alumniNewsLazyState.totalCount !== null
                ? Math.max(alumniNewsLazyState.totalCount, allFeedPosts.length)
                : allFeedPosts.length;
            countBadge.textContent = String(displayCount);
        }

        if (!alumniNewsLazyState.hasMore) {
            teardownAlumniNewsObserver();
        }
    } catch (error) {
        console.error('Failed to lazy-load additional alumni news posts:', error);
        alumniNewsLazyState.hasError = true;
    } finally {
        alumniNewsLazyState.isLoading = false;
        renderAlumniNewsLazyStatus();

        // If sentinel is still within viewport (e.g. tall display or active category filter), fetch next batch smoothly
        if (alumniNewsLazyState.hasMore && !alumniNewsLazyState.hasError) {
            const sentinel = document.getElementById('alumniNewsLoadSentinel');
            if (sentinel) {
                const rect = sentinel.getBoundingClientRect();
                if (rect.top <= window.innerHeight + 240) {
                    setTimeout(() => void loadNextAlumniNewsPage(), 80);
                }
            }
        }
    }
}

window.retryLoadMoreAlumniNews = function retryLoadMoreAlumniNews() {
    alumniNewsLazyState.hasError = false;
    void loadNextAlumniNewsPage();
};

function initNewsFeed(serverNews, pagination = null) {
    const initial = Array.isArray(serverNews) ? serverNews : [];
    alumniNewsLazyState.loadedIds = new Set();
    allFeedPosts = [];

    initial.forEach((post) => {
        const pid = Number(post.id || 0);
        if (pid > 0 && alumniNewsLazyState.loadedIds.has(pid)) return;
        if (pid > 0) alumniNewsLazyState.loadedIds.add(pid);
        allFeedPosts.push(post);
    });

    if (pagination && typeof pagination === 'object') {
        alumniNewsLazyState.hasMore = Boolean(pagination.has_more && pagination.next_cursor);
        alumniNewsLazyState.nextCursor = pagination.next_cursor || null;
        alumniNewsLazyState.totalCount = typeof pagination.total_count === 'number'
            ? pagination.total_count
            : allFeedPosts.length;
    } else {
        alumniNewsLazyState.hasMore = false;
        alumniNewsLazyState.nextCursor = null;
        alumniNewsLazyState.totalCount = allFeedPosts.length;
    }
    alumniNewsLazyState.isLoading = false;
    alumniNewsLazyState.hasError = false;

    const countBadge = document.getElementById('feedCountAll');
    if (countBadge) {
        countBadge.textContent = String(alumniNewsLazyState.totalCount ?? allFeedPosts.length);
    }

    setupFeedControls();
    setupImageLightbox();
    renderFilteredFeed();
    renderAlumniNewsLazyStatus();
    setupAlumniNewsInfiniteScroll();
}

function setupFeedControls() {
    const filterTabs = document.getElementById('feedFilterTabs');
    if (filterTabs && !filterTabs.dataset.bound) {
        filterTabs.dataset.bound = 'true';
        filterTabs.addEventListener('click', (e) => {
            const btn = e.target.closest('.feed-tab-btn');
            if (!btn) return;
            const category = btn.dataset.category || 'all';
            activeFeedCategory = category;

            filterTabs.querySelectorAll('.feed-tab-btn').forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');

            renderFilteredFeed();
        });
    }

    const searchInput = document.getElementById('feedSearchInput');
    const searchClear = document.getElementById('feedSearchClear');
    if (searchInput && !searchInput.dataset.bound) {
        searchInput.dataset.bound = 'true';
        searchInput.addEventListener('input', () => {
            feedSearchQuery = searchInput.value.trim().toLowerCase();
            if (searchClear) {
                searchClear.style.display = feedSearchQuery ? 'inline-flex' : 'none';
            }
            renderFilteredFeed();
        });
    }

    if (searchClear && !searchClear.dataset.bound) {
        searchClear.dataset.bound = 'true';
        searchClear.addEventListener('click', () => {
            if (searchInput) searchInput.value = '';
            feedSearchQuery = '';
            searchClear.style.display = 'none';
            renderFilteredFeed();
            if (searchInput) searchInput.focus();
        });
    }
}

function renderFilteredFeed() {
    let filtered = allFeedPosts;

    if (activeFeedCategory && activeFeedCategory !== 'all') {
        filtered = filtered.filter((post) => {
            const cat = getPostCategory(post);
            return cat.slug === activeFeedCategory;
        });
    }

    if (feedSearchQuery) {
        filtered = filtered.filter((post) => {
            const title = (post.title || '').toLowerCase();
            const content = (post.content || post.description || '').toLowerCase();
            const author = (post.author || '').toLowerCase();
            return title.includes(feedSearchQuery) || content.includes(feedSearchQuery) || author.includes(feedSearchQuery);
        });
    }

    renderNewsCards('alumniNewsGrid', filtered);
    if (typeof renderAlumniEventAnnouncements === 'function' && Array.isArray(window.__alumniEventsList)) {
        renderAlumniEventAnnouncements(window.__alumniEventsList, feedSearchQuery || '');
    }

    if (isAlumniNewsLazyPage() && alumniNewsLazyState.hasMore && !alumniNewsLazyState.isLoading && !alumniNewsLazyState.hasError) {
        const sentinel = document.getElementById('alumniNewsLoadSentinel');
        if (sentinel && sentinel.getBoundingClientRect().top <= window.innerHeight + 240) {
            void loadNextAlumniNewsPage();
        }
    }
}

/* ==========================================================================
   Engaging Community Sidebar Widgets
   ========================================================================== */

function initFeedWidgets(user, events, surveys, news) {
    // 1. Identity snapshot details
    const userDept = document.getElementById('widgetUserDept');
    if (userDept) {
        const dept = user?.course || user?.department || user?.program || 'Bachelor of Science in Information Technology';
        userDept.textContent = dept;
    }

    // 2. Upcoming Event Spotlight
    const spotlightWidget = document.getElementById('widgetEventSpotlight');
    if (spotlightWidget && Array.isArray(events)) {
        const upcomingEvents = events.filter((e) => {
            const iso = e.datetime || (e.date && e.time ? `${e.date}T${e.time}` : e.date);
            const d = new Date(iso);
            return !Number.isNaN(d.getTime()) && d.getTime() >= Date.now();
        }).sort((a, b) => {
            const da = new Date(a.datetime || (a.date && a.time ? `${a.date}T${a.time}` : a.date));
            const db = new Date(b.datetime || (b.date && b.time ? `${b.date}T${b.time}` : b.date));
            return da - db;
        });

        const targetEvent = upcomingEvents[0] || events[0];
        if (targetEvent) {
            const titleEl = document.getElementById('widgetEventTitle');
            const timeEl = document.getElementById('widgetEventTime');
            const locEl = document.getElementById('widgetEventLocation');
            const monthEl = document.getElementById('widgetEventMonth');
            const dayEl = document.getElementById('widgetEventDay');
            const countdownEl = document.getElementById('widgetEventCountdown');

            if (titleEl) titleEl.textContent = targetEvent.name || targetEvent.title || 'Alumni Gathering';
            if (timeEl) timeEl.textContent = targetEvent.time || (targetEvent.datetime ? formatDateTime(targetEvent.datetime) : 'Check event schedule');
            if (locEl) locEl.textContent = targetEvent.location || 'USTP Campus / Online';

            const iso = targetEvent.datetime || (targetEvent.date && targetEvent.time ? `${targetEvent.date}T${targetEvent.time}` : targetEvent.date);
            const eventDate = new Date(iso);
            if (!Number.isNaN(eventDate.getTime())) {
                const monthNames = ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'];
                if (monthEl) monthEl.textContent = monthNames[eventDate.getMonth()];
                if (dayEl) dayEl.textContent = String(eventDate.getDate()).padStart(2, '0');

                const diffDays = Math.ceil((eventDate.getTime() - Date.now()) / (1000 * 60 * 60 * 24));
                if (countdownEl) {
                    if (diffDays <= 0) countdownEl.textContent = 'Today!';
                    else if (diffDays === 1) countdownEl.textContent = 'Tomorrow';
                    else countdownEl.textContent = `In ${diffDays} days`;
                }
            }
        }
    }

    // 3. Community Pulse interactive poll
    initCommunityPoll();

    // 4. Survey reminder widget
    renderSurveyReminderWidget(surveys);
}

function initCommunityPoll() {
    const pollContainer = document.getElementById('widgetCommunityPoll');
    if (!pollContainer) return;

    const STORAGE_KEY = 'alumni_community_poll_state_v1';
    let pollData;
    try {
        pollData = JSON.parse(localStorage.getItem(STORAGE_KEY) || 'null');
    } catch (_) {
        pollData = null;
    }

    if (!pollData || typeof pollData !== 'object' || !pollData.votes) {
        pollData = {
            votes: { '1': 54, '2': 78, '3': 43, '4': 25 },
            userChoice: null,
        };
    }

    function renderPoll() {
        const total = Object.values(pollData.votes).reduce((sum, n) => sum + Number(n), 0);
        const voteCountEl = document.getElementById('pollVoteCount');
        const statusNote = document.getElementById('pollStatusNote');

        if (voteCountEl) {
            voteCountEl.innerHTML = `<i class="fas fa-users"></i> ${total} votes cast`;
        }
        if (statusNote) {
            if (pollData.userChoice) {
                statusNote.textContent = '✓ You voted! Thank you';
                statusNote.style.color = '#10b981';
            } else {
                statusNote.textContent = 'Click an option to vote';
                statusNote.style.color = '';
            }
        }

        const buttons = pollContainer.querySelectorAll('.poll-option-btn');
        buttons.forEach((btn) => {
            const choiceId = btn.dataset.pollChoice;
            const count = pollData.votes[choiceId] || 0;
            const pct = total > 0 ? Math.round((count / total) * 100) : 0;

            const pctEl = btn.querySelector('.poll-choice-percent');
            const barEl = btn.querySelector('.poll-choice-bar');

            if (pctEl) pctEl.textContent = `${pct}%`;
            if (barEl) barEl.style.width = `${pct}%`;

            if (pollData.userChoice === choiceId) {
                btn.classList.add('selected');
            } else {
                btn.classList.remove('selected');
            }
        });
    }

    renderPoll();

    if (!pollContainer.dataset.bound) {
        pollContainer.dataset.bound = 'true';
        pollContainer.addEventListener('click', (e) => {
            const btn = e.target.closest('.poll-option-btn');
            if (!btn) return;
            const choiceId = btn.dataset.pollChoice;
            if (!choiceId) return;

            if (pollData.userChoice === choiceId) {
                showAlumniToast('You already voted for this option!');
                return;
            }

            // Adjust vote counts
            if (pollData.userChoice && pollData.votes[pollData.userChoice] > 0) {
                pollData.votes[pollData.userChoice]--;
            }

            pollData.votes[choiceId] = (pollData.votes[choiceId] || 0) + 1;
            pollData.userChoice = choiceId;

            try {
                localStorage.setItem(STORAGE_KEY, JSON.stringify(pollData));
            } catch (_) { }

            renderPoll();
            showAlumniToast('Your vote has been counted! Thank you for participating.');
        });
    }
}

function renderSurveyReminderWidget(surveys) {
    const surveyReminder = document.getElementById('widgetSurveyReminder');
    if (!surveyReminder) return;

    const pending = getPendingUnansweredSurveys(surveys);
    const titleEl = document.getElementById('widgetSurveyTitle');
    const descEl = document.getElementById('widgetSurveyDesc');
    const badgeEl = document.getElementById('widgetSurveyBadge');
    const btnEl = document.getElementById('widgetSurveyBtn');

    if (pending.length > 0) {
        const topSurvey = pending[0];
        if (titleEl) titleEl.textContent = topSurvey.title || 'Alumni Survey';
        if (descEl) descEl.textContent = topSurvey.description || 'Your answers take ~2 minutes and help shape future university initiatives.';
        if (badgeEl) {
            badgeEl.textContent = `${pending.length} Action Needed`;
            badgeEl.className = 'widget-badge new-badge';
        }
        if (btnEl) {
            btnEl.href = getSurveyRespondUrl(topSurvey.id);
            btnEl.innerHTML = '<i class="fas fa-reply"></i> Answer Survey';
        }
    } else {
        if (titleEl) titleEl.textContent = 'All Caught Up!';
        if (descEl) descEl.textContent = 'Thank you for keeping your feedback updated. You will receive an alert when a new survey is available.';
        if (badgeEl) {
            badgeEl.textContent = 'Completed ✓';
            badgeEl.className = 'widget-badge done-badge';
        }
        if (btnEl) {
            btnEl.href = 'Surveys.html';
            btnEl.innerHTML = '<i class="fas fa-list-check"></i> View Surveys';
        }
    }
}

/**
 * Survey picker cards: title only, Respond opens SurveyRespond.html (max 3 columns — see CSS).
 */
let _alumniSurveysAllCache = [];
let _alumniSurveyFilter = 'all';
let _alumniSurveySearch = '';

function setAlumniSurveyFilter(filter) {
    _alumniSurveyFilter = filter || 'all';
    document.querySelectorAll('[data-survey-filter]').forEach((btn) => {
        btn.classList.toggle('active', btn.getAttribute('data-survey-filter') === _alumniSurveyFilter);
    });
    renderSurveyCards('alumniSurveysGrid', _alumniSurveysAllCache);
}

function handleAlumniSurveySearch() {
    const input = document.getElementById('alumniSurveySearchInput');
    _alumniSurveySearch = (input ? input.value : '').trim().toLowerCase();
    renderSurveyCards('alumniSurveysGrid', _alumniSurveysAllCache);
}

function renderSurveyCards(targetId, surveys, limit = null) {
    const container = document.getElementById(targetId);
    if (!container) return;

    const allSurveys = Array.isArray(surveys) ? surveys : [];
    const isSurveysPageGrid = targetId === 'alumniSurveysGrid';

    if (isSurveysPageGrid) {
        _alumniSurveysAllCache = allSurveys;
        const totalCount = allSurveys.length;
        const doneCount = allSurveys.filter((s) => Boolean(s.alreadyResponded)).length;
        const openCount = allSurveys.filter((s) => !Boolean(s.alreadyResponded) && Boolean(s.isAcceptingResponses)).length;
        const statTotal = document.getElementById('alumniSurveyStatTotal');
        const statOpen = document.getElementById('alumniSurveyStatOpen');
        const statDone = document.getElementById('alumniSurveyStatDone');
        if (statTotal) statTotal.textContent = String(totalCount);
        if (statOpen) statOpen.textContent = String(openCount);
        if (statDone) statDone.textContent = String(doneCount);
    }

    let list = limit ? allSurveys.slice(0, limit) : allSurveys.slice();

    if (isSurveysPageGrid) {
        if (_alumniSurveyFilter === 'open') {
            list = list.filter((s) => !Boolean(s.alreadyResponded) && Boolean(s.isAcceptingResponses));
        } else if (_alumniSurveyFilter === 'submitted') {
            list = list.filter((s) => Boolean(s.alreadyResponded));
        } else if (_alumniSurveyFilter === 'closed') {
            list = list.filter((s) => !Boolean(s.alreadyResponded) && !Boolean(s.isAcceptingResponses));
        }

        if (_alumniSurveySearch) {
            list = list.filter((s) => {
                const hay = `${s.title || ''} ${s.description || ''}`.toLowerCase();
                return hay.includes(_alumniSurveySearch);
            });
        }
    }

    if (list.length === 0) {
        if (isSurveysPageGrid && allSurveys.length > 0) {
            container.innerHTML = createEmptyState('fa-filter', 'No matching surveys', 'Try clearing your search or selecting another status filter.');
        } else {
            container.innerHTML = createEmptyState('fa-clipboard-question', 'No surveys available', 'When staff publishes surveys, you will see them here.');
        }
        return;
    }

    container.innerHTML = list.map((survey) => {
        const responded = Boolean(survey.alreadyResponded);
        const closed = !Boolean(survey.isAcceptingResponses);
        const allowMulti = Boolean(survey.allowMultipleResponses);
        const responseCount = Number(survey.responseCount || 0);
        const respondHref = getSurveyRespondUrl(survey.id);
        const categories = getSurveyCategoryGroups(survey);
        const sectionCount = categories.length;
        const qNote = categories.reduce((total, category) => total + category.questions.length, 0);

        const cardMods = [responded ? 'survey-pick-card--done' : '', closed ? 'survey-pick-card--closed' : ''].filter(Boolean).join(' ');

        let statusPillHtml;
        if (responded) {
            statusPillHtml = `<span class="survey-card-pill is-done"><i class="fas fa-circle-check"></i> Submitted</span>`;
        } else if (closed) {
            statusPillHtml = `<span class="survey-card-pill is-closed"><i class="fas fa-lock"></i> Closed</span>`;
        } else {
            statusPillHtml = `<span class="survey-card-pill is-open"><i class="fas fa-bolt"></i> Open</span>`;
        }

        let footerHtml;
        if (responded) {
            footerHtml = `
                <span class="survey-pick-card-status"><i class="fas fa-circle-check"></i> Completed</span>
                <a class="button-secondary survey-view-btn" href="${escapeHtml(respondHref)}"><i class="fas fa-eye"></i><span>View</span></a>
            `;
        } else if (closed) {
            footerHtml = `
                <span class="survey-pick-card-closed-label"><i class="fas fa-lock"></i> Unavailable</span>
                <a class="button-secondary survey-view-btn" href="${escapeHtml(respondHref)}"><i class="fas fa-eye"></i><span>View Survey</span></a>
            `;
        } else {
            footerHtml = `<a class="button-primary survey-respond-btn" href="${escapeHtml(respondHref)}"><span>Start Survey</span><i class="fas fa-arrow-right"></i></a>`;
        }

        const descSnippet = String(survey.description || '').trim();
        const availabilityNote = getSurveyAvailabilityNote(survey);
        const extraMeta = [
            availabilityNote,
            responseCount > 0 ? `${responseCount} past submission${responseCount === 1 ? '' : 's'}` : '',
            allowMulti ? 'Multiple responses allowed' : ''
        ].filter(Boolean).join(' · ');

        return `
        <article class="survey-pick-card ${cardMods}">
            <div class="survey-pick-card-inner">
                <div class="survey-pick-card-top">
                    ${statusPillHtml}
                    <span class="survey-card-count-chip">${sectionCount} section${sectionCount === 1 ? '' : 's'} · ${qNote} Q${qNote === 1 ? '' : 's'}</span>
                </div>
                <h4 class="survey-pick-card-title">${escapeHtml(survey.title || 'Survey')}</h4>
                ${descSnippet ? `<p class="survey-pick-card-desc">${escapeHtml(descSnippet)}</p>` : ''}
                <p class="survey-pick-card-meta"><i class="far fa-clock" aria-hidden="true"></i> <span>${escapeHtml(extraMeta)}</span></p>
                <div class="survey-pick-card-footer">
                    ${footerHtml}
                </div>
            </div>
        </article>`;
    }).join('');
}

let surveyRespondSession = {
    surveyId: null,
    currentCatIndex: 0,
    history: [0],
    answers: {},
};

function getSurveyCategoryGroups(survey) {
    if (Array.isArray(survey?.categories) && survey.categories.length > 0) {
        return survey.categories.map((category) => ({
            id: Number(category.id || 0) || category.id || null,
            name: category.name || category.category_name || '',
            description: category.description || '',
            questions: Array.isArray(category.questions) ? category.questions.map((question) => ({
                id: Number(question.id || 0) || question.id || null,
                text: question.text || '',
                type: question.type || 'multiple_choice',
                required: question.required === true || question.required === 1 || question.required === '1' || question.required === 'true',
                choices: Array.isArray(question.choices) ? [...question.choices] : [],
                options: Array.isArray(question.options) ? [...question.options] : [],
                logic: question.logic || null,
                ratingMin: question.ratingMin,
                ratingMax: question.ratingMax,
                ratingMinLabel: question.ratingMinLabel,
                ratingMaxLabel: question.ratingMaxLabel,
            })) : [],
        }));
    }

    const fallbackQuestions = Array.isArray(survey?.questions) ? survey.questions : [];
    if (fallbackQuestions.length === 0) {
        return [];
    }

    return [{
        id: null,
        name: 'General',
        description: '',
        questions: fallbackQuestions.map((question) => ({
            id: Number(question.id || 0) || question.id || null,
            text: question.text || '',
            type: question.type || 'multiple_choice',
            required: question.required === true || question.required === 1 || question.required === '1' || question.required === 'true',
            choices: Array.isArray(question.choices) ? [...question.choices] : [],
            options: Array.isArray(question.options) ? [...question.options] : [],
            logic: question.logic || null,
            ratingMin: question.ratingMin,
            ratingMax: question.ratingMax,
            ratingMinLabel: question.ratingMinLabel,
            ratingMaxLabel: question.ratingMaxLabel,
        })),
    }];
}

function formatSurveyDatetimeLabel(value) {
    if (!value) return 'Not set';

    const parsed = new Date(String(value).replace(' ', 'T'));
    if (Number.isNaN(parsed.getTime())) {
        return String(value);
    }

    return parsed.toLocaleString([], {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}

function getSurveyAvailabilityNote(survey) {
    const openAt = survey?.openDateTime;
    const closeAt = survey?.closeDateTime;
    const accepting = Boolean(survey?.isAcceptingResponses);
    const now = Date.now();
    const openTime = openAt ? new Date(String(openAt).replace(' ', 'T')).getTime() : null;

    if (accepting) {
        if (openAt && closeAt) {
            return `Open from ${formatSurveyDatetimeLabel(openAt)} until ${formatSurveyDatetimeLabel(closeAt)}`;
        }
        if (closeAt) {
            return `Open until ${formatSurveyDatetimeLabel(closeAt)}`;
        }
        if (openAt) {
            return `Opened ${formatSurveyDatetimeLabel(openAt)}`;
        }
        return 'Open now';
    }

    if (openAt && !Number.isNaN(openTime) && openTime !== null && now < openTime) {
        return `Opens ${formatSurveyDatetimeLabel(openAt)}`;
    }
    if (closeAt) {
        return `Closed ${formatSurveyDatetimeLabel(closeAt)}`;
    }
    return 'Not accepting responses';
}

function renderSurveyDetailForm(mountId, survey) {
    const mount = document.getElementById(mountId);
    if (!mount || !survey) return;

    const responded = Boolean(survey.alreadyResponded);
    const closed = !Boolean(survey.isAcceptingResponses);
    const allowMulti = Boolean(survey.allowMultipleResponses);
    const responseCount = Number(survey.responseCount || 0);

    const formLocked = closed || responded;
    const sid = survey.id;
    const categories = getSurveyCategoryGroups(survey);
    const totalCategories = categories.length;
    const totalQuestions = categories.reduce((total, category) => total + category.questions.length, 0);

    // Initialize session if new survey
    if (surveyRespondSession.surveyId !== sid) {
        surveyRespondSession = {
            surveyId: sid,
            currentCatIndex: 0,
            history: [0],
            answers: {},
        };
    }

    if (surveyRespondSession.currentCatIndex >= totalCategories) {
        surveyRespondSession.currentCatIndex = 0;
        surveyRespondSession.history = [0];
    }

    const currentCatIndex = surveyRespondSession.currentCatIndex;
    const currentCategory = categories[currentCatIndex] || { name: 'General', questions: [] };
    const categoriesLeft = totalCategories - currentCatIndex - 1;
    const progressPercent = totalCategories > 0 ? Math.round(((currentCatIndex + 1) / totalCategories) * 100) : 100;

    const descHtml = survey.description
        ? `<p class="section-note survey-detail-desc">${escapeHtml(survey.description)}</p>`
        : '';

    const closedBanner = closed
        ? `<p class="survey-closed-banner"><i class="fas fa-lock"></i> This survey is not accepting responses right now. Questions are shown for reference only.</p>`
        : '';

    let respondedBannerHtml = '';
    if (responded && !closed) {
        respondedBannerHtml = `<p class="survey-responded-banner"><i class="fas fa-circle-check"></i> You already submitted this survey (${responseCount} total submission${responseCount === 1 ? '' : 's'} on file).</p>`;
    } else if (survey.canResubmit && !closed) {
        const revStatusLabel = String(survey.latestReviewStatus || 'needs_revision').replace('_', ' ');
        const revComment = String(survey.latestReviewComment || '').trim();
        respondedBannerHtml = `<div style="margin:0 0 14px;padding:12px 14px;border-radius:10px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:13px;line-height:1.45;">
            <strong><i class="fas fa-rotate-left"></i> Resubmission Requested (${escapeHtml(revStatusLabel)})</strong>
            ${revComment ? `<p style="margin:6px 0 0;">Coordinator remarks: ${escapeHtml(revComment)}</p>` : '<p style="margin:6px 0 0;">Please review your answers and upload updated Proof of Employment if applicable, then submit again.</p>'}
        </div>`;
    }

    const isFirstStep = surveyRespondSession.history.length <= 1;
    const isLastStep = currentCatIndex === totalCategories - 1;
    const showSubmit = !closed && !responded;

    // Calculate question offset
    let questionOffset = 0;
    for (let i = 0; i < currentCatIndex; i++) {
        questionOffset += (categories[i]?.questions?.length || 0);
    }

    const visitedSet = new Set(Array.isArray(surveyRespondSession.history) ? surveyRespondSession.history : [0]);

    const outlineItemsHtml = categories.map((cat, idx) => {
        const isCurrent = idx === currentCatIndex;
        const isVisited = visitedSet.has(idx) && !isCurrent;
        const qCount = Array.isArray(cat.questions) ? cat.questions.length : 0;
        const stateClass = isCurrent ? 'is-current' : (isVisited ? 'is-done' : 'is-upcoming');
        return `
            <div class="survey-outline-item ${stateClass}">
                <span class="survey-outline-marker">
                    ${isVisited ? '<i class="fas fa-check" aria-hidden="true"></i>' : (idx + 1)}
                </span>
                <div class="survey-outline-copy">
                    <span class="survey-outline-name">${escapeHtml(cat.name || `Section ${idx + 1}`)}</span>
                    <span class="survey-outline-meta">${qCount} question${qCount === 1 ? '' : 's'}</span>
                </div>
            </div>
        `;
    }).join('');

    mount.innerHTML = `
        <div class="survey-detail-inner survey-respond-grid${formLocked ? ' survey-detail-inner--locked' : ''}">
            <!-- Left Sticky Progress & Section Outline Rail -->
            <aside class="survey-respond-rail" aria-label="Survey progress and sections">
                <div class="survey-respond-progress-card">
                    <div class="survey-respond-progress-top">
                        <div class="survey-respond-step-badge">
                            <i class="fas fa-layer-group" aria-hidden="true"></i>
                            <span>Section ${currentCatIndex + 1} of ${totalCategories}</span>
                        </div>
                        <span class="survey-respond-pct-label">${progressPercent}%</span>
                    </div>
                    <div class="survey-respond-progress-track">
                        <div class="survey-respond-progress-fill" style="width: ${progressPercent}%;"></div>
                    </div>
                    <div class="survey-respond-remaining-badge">
                        ${categoriesLeft > 0
            ? `<i class="fas fa-hourglass-half" aria-hidden="true"></i> ${categoriesLeft} section${categoriesLeft === 1 ? '' : 's'} remaining`
            : `<i class="fas fa-flag-checkered" aria-hidden="true"></i> Final section`}
                    </div>
                </div>

                <div class="survey-outline-card">
                    <div class="survey-outline-head">
                        <span>Survey Sections</span>
                        <span class="survey-outline-count">${totalCategories}</span>
                    </div>
                    <div class="survey-outline-list">
                        ${outlineItemsHtml}
                    </div>
                </div>

                <div class="survey-rail-tip">
                    <i class="fas fa-shield-halved" aria-hidden="true"></i>
                    <p>Required fields are marked with <strong>*</strong>. Your answers stay saved as you move between sections.</p>
                </div>
            </aside>

            <!-- Right Main Question Canvas -->
            <div class="survey-respond-main">
                ${closedBanner}
                ${respondedBannerHtml}
                ${descHtml ? `<div class="survey-detail-desc-card">${descHtml}</div>` : ''}

                <!-- Active Category Card -->
                <div class="survey-respond-category-card">
                    <div class="survey-respond-category-header">
                        <div class="survey-respond-category-title-row">
                            <span class="survey-respond-cat-num">${currentCatIndex + 1}</span>
                            <div class="survey-respond-category-heading-copy">
                                <span class="survey-respond-category-kicker">Section ${currentCatIndex + 1} of ${totalCategories}</span>
                                <h2 class="survey-respond-category-title">${escapeHtml(currentCategory.name || 'General')}</h2>
                            </div>
                        </div>
                        ${currentCategory.description ? `<p class="survey-respond-category-description">${escapeHtml(currentCategory.description)}</p>` : ''}
                    </div>

                    <div class="survey-question-list">
                        ${(currentCategory.questions || []).length === 0
                ? `<div class="survey-empty-section"><i class="fas fa-inbox"></i><span>No questions in this section.</span></div>`
                : currentCategory.questions.map((question, index) => {
                    const isReq = isAlumniSurveyQuestionRequired(question);
                    return `
                                <div class="survey-question-item">
                                    <div class="survey-question-text">
                                        <span class="survey-question-num">${questionOffset + index + 1}</span>
                                        <span class="survey-question-prompt">
                                            ${escapeHtml(question.text || '')}
                                            ${isReq
                            ? '<span class="survey-question-req-star" title="Required">*</span>'
                            : '<span class="survey-question-optional-tag">Optional</span>'}
                                        </span>
                                    </div>
                                    <div class="survey-question-control">
                                        ${renderSurveyAnswerInput(sid, question, formLocked)}
                                    </div>
                                </div>
                                `;
                }).join('')}
                    </div>
                </div>

                <!-- Stepper Action Navigation -->
                <div class="survey-actions survey-respond-nav-actions">
                    <div class="survey-nav-left">
                        ${!isFirstStep
                ? `<button class="button-secondary survey-nav-btn-back" type="button" onclick="surveyRespondGoBack(${sid})">
                                <i class="fas fa-arrow-left"></i> Previous
                            </button>`
                : `<a class="button-secondary survey-nav-btn-back" href="Surveys.html">
                                <i class="fas fa-arrow-left"></i> All Surveys
                            </a>`}
                    </div>

                    <span class="survey-nav-step-hint">Section ${currentCatIndex + 1} of ${totalCategories}</span>

                    <div class="survey-nav-right">
                        ${showSubmit
                ? (isLastStep
                    ? `<button class="button-primary survey-btn-submit" type="button" onclick="surveyRespondNextOrSubmit(${sid})">
                                    <i class="fas fa-paper-plane"></i> Submit Answers
                                </button>`
                    : `<button class="button-primary survey-nav-btn-next" type="button" onclick="surveyRespondNextOrSubmit(${sid})">
                                    Continue <i class="fas fa-arrow-right"></i>
                                </button>`)
                : (!isLastStep
                    ? `<button class="button-secondary survey-nav-btn-next" type="button" onclick="surveyRespondNextOrSubmit(${sid})">
                                    Next Section <i class="fas fa-arrow-right"></i>
                                </button>`
                    : `<p class="section-note survey-actions-note">${closed ? 'This survey is closed.' : 'You have already submitted.'}</p>`)}
                    </div>
                </div>
            </div>
        </div>
    `;

    // Restore any previously answered inputs
    restoreCategoryAnswers(sid, currentCategory);

    const pageTitle = document.getElementById('surveyRespondPageTitle');
    const pageSub = document.getElementById('surveyRespondPageSubtitle');
    const heroBadge = document.getElementById('surveyRespondHeroBadge');
    const heroProgressFill = document.getElementById('surveyRespondHeroProgressFill');
    if (pageTitle) pageTitle.textContent = survey.title || 'Survey';
    if (heroProgressFill) heroProgressFill.style.width = `${progressPercent}%`;
    if (heroBadge) {
        if (responded) {
            heroBadge.innerHTML = '<i class="fas fa-circle-check" aria-hidden="true"></i><span>Submitted</span>';
        } else if (closed) {
            heroBadge.innerHTML = '<i class="fas fa-lock" aria-hidden="true"></i><span>Read-Only</span>';
        } else {
            heroBadge.innerHTML = `<i class="fas fa-layer-group" aria-hidden="true"></i><span>Section ${currentCatIndex + 1} of ${totalCategories}</span>`;
        }
    }
    if (pageSub) {
        if (responded) {
            pageSub.textContent = 'Your submission for this survey is on file.';
        } else if (closed) {
            pageSub.textContent = `${getSurveyAvailabilityNote(survey)}. Questions below are read-only.`;
        } else {
            pageSub.textContent = totalQuestions
                ? `${getSurveyAvailabilityNote(survey)} · ${totalQuestions} total question${totalQuestions === 1 ? '' : 's'} across ${totalCategories} section${totalCategories === 1 ? '' : 's'}.`
                : 'No questions are available for this survey yet.';
        }
    }
}

function restoreCategoryAnswers(surveyId, category) {
    if (!category || !Array.isArray(category.questions)) return;
    category.questions.forEach((question) => {
        const qId = question.id;
        const saved = surveyRespondSession.answers[qId];
        if (!saved) return;

        const input = document.querySelector(`[data-survey-id="${surveyId}"][data-question-id="${qId}"]`);
        if (!input) return;

        if (question.type === 'checkbox') {
            const selectedSet = new Set((Array.isArray(saved.choice_ids) ? saved.choice_ids : []).map((v) => String(v)));
            input.querySelectorAll('input[type="checkbox"]').forEach((cb) => {
                cb.checked = selectedSet.has(String(cb.value));
            });
        } else if (question.type === 'multiple_choice') {
            if (saved.choice_id !== undefined && saved.choice_id !== null) {
                input.value = String(saved.choice_id);
            }
        } else if (question.type !== 'image') {
            if (saved.answer_text !== undefined) {
                input.value = saved.answer_text;
            }
        }
    });
}

function saveCurrentCategoryAnswers(surveyId, category) {
    if (!category || !Array.isArray(category.questions)) return true;

    category.questions.forEach((question) => {
        const qId = question.id;
        const input = document.querySelector(`[data-survey-id="${surveyId}"][data-question-id="${qId}"]`);
        if (!input) return;

        input.classList.remove('error');

        if (question.type === 'image') {
            const file = input.files ? input.files[0] : null;
            if (file) {
                surveyRespondSession.answers[qId] = {
                    question_id: qId,
                    file: file,
                    answer_text: '',
                };
            }
            return;
        }

        if (question.type === 'checkbox') {
            const checkedIds = Array.from(input.querySelectorAll('input[type="checkbox"]:checked'))
                .map((cb) => Number(cb.value))
                .filter((n) => Number.isFinite(n) && n > 0);
            if (checkedIds.length > 0) {
                surveyRespondSession.answers[qId] = {
                    question_id: qId,
                    choice_ids: checkedIds,
                };
            } else {
                delete surveyRespondSession.answers[qId];
            }
            return;
        }

        const rawValue = String(input.value || '').trim();
        if (rawValue) {
            if (question.type === 'multiple_choice') {
                surveyRespondSession.answers[qId] = {
                    question_id: qId,
                    choice_id: Number(rawValue),
                };
            } else {
                surveyRespondSession.answers[qId] = {
                    question_id: qId,
                    answer_text: rawValue,
                };
            }
        } else {
            delete surveyRespondSession.answers[qId];
        }
    });

    return true;
}

function pruneDivergentAnswers(categories) {
    const activeCatIndices = new Set(surveyRespondSession.history);
    const activeQuestionIds = new Set();
    categories.forEach((cat, idx) => {
        if (activeCatIndices.has(idx)) {
            (cat.questions || []).forEach(q => {
                activeQuestionIds.add(Number(q.id));
                activeQuestionIds.add(String(q.id));
            });
        }
    });

    Object.keys(surveyRespondSession.answers).forEach(qId => {
        if (!activeQuestionIds.has(Number(qId)) && !activeQuestionIds.has(String(qId))) {
            delete surveyRespondSession.answers[qId];
        }
    });
}

const ALUMNI_PREMADE_REQUIRED_QUESTIONS = new Set([
    'what is your employment status',
    'how long did it take you to find your first job after graduation',
    'is your job related to your degree',
    'name of employment business or company',
]);

function normalizeAlumniSurveyQuestionText(text) {
    return String(text || '')
        .toLowerCase()
        .replace(/[^a-z0-9\s]/g, '')
        .replace(/\s+/g, ' ')
        .trim();
}

function isAlumniSurveyQuestionRequired(question) {
    if (!question) return false;
    if (
        question.required === true
        || question.required === 1
        || question.required === '1'
        || question.required === 'true'
        || question.isPreMade === true
    ) {
        return true;
    }
    const norm = normalizeAlumniSurveyQuestionText(question.text || question.question_text || '');
    return ALUMNI_PREMADE_REQUIRED_QUESTIONS.has(norm);
}

function showSurveySectionValidationError(message) {
    let banner = document.getElementById('surveySectionValidationError');
    const host = document.querySelector('.survey-question-list');
    if (!host) return;

    if (!message) {
        if (banner) banner.remove();
        return;
    }

    if (!banner) {
        banner = document.createElement('div');
        banner.id = 'surveySectionValidationError';
        banner.setAttribute('role', 'alert');
        banner.style.cssText = 'position:sticky;top:12px;z-index:1500;display:flex;align-items:center;gap:8px;margin-bottom:14px;padding:10px 14px;border-radius:10px;background:#fef2f2;border:1.5px solid #f87171;color:#b91c1c;font-size:13px;font-weight:600;box-shadow:0 10px 26px rgba(185,28,28,0.16);';
        host.parentElement?.insertBefore(banner, host);
    }
    banner.innerHTML = `<i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>${escapeHtml(message)}</span>`;
    showAlumniToast(message, 'error');
}

function validateCategoryAnswers(surveyId, category) {
    showSurveySectionValidationError('');
    if (!category || !Array.isArray(category.questions) || category.questions.length === 0) {
        return { valid: true };
    }

    let valid = true;
    let missingCount = 0;
    let firstUnansweredItem = null;
    let firstUnansweredInput = null;

    // Reset previous error classes
    document.querySelectorAll('.survey-question-item--error').forEach((el) => el.classList.remove('survey-question-item--error'));
    document.querySelectorAll('.survey-answer-input.input-error').forEach((el) => el.classList.remove('input-error'));

    category.questions.forEach((question) => {
        if (!isAlumniSurveyQuestionRequired(question)) {
            // Optional question: allow it to be blank or null
            return;
        }

        const qId = Number(question.id || 0) || question.id;
        const input = document.querySelector(`[data-survey-id="${surveyId}"][data-question-id="${qId}"]`);
        if (!input) return;

        let hasAnswer = false;

        if (question.type === 'image') {
            const hasFile = (input.files && input.files.length > 0) || Boolean(surveyRespondSession.answers[qId]?.file);
            hasAnswer = Boolean(hasFile);
        } else if (question.type === 'checkbox') {
            hasAnswer = input.querySelectorAll('input[type="checkbox"]:checked').length > 0;
        } else if (question.type === 'multiple_choice' || question.type === 'rating') {
            const val = String(input.value || '').trim();
            hasAnswer = val !== '';
        } else {
            // Text answer (reject whitespace-only)
            const val = String(input.value || '').trim();
            hasAnswer = val.length > 0;
        }

        if (!hasAnswer) {
            valid = false;
            missingCount++;

            input.classList.add('input-error');
            const questionItem = input.closest('.survey-question-item');
            if (questionItem) {
                questionItem.classList.add('survey-question-item--error');
            }

            if (!firstUnansweredItem && questionItem) {
                firstUnansweredItem = questionItem;
            }
            if (!firstUnansweredInput) {
                firstUnansweredInput = input;
            }

            const clearHandler = () => {
                input.classList.remove('input-error');
                if (questionItem) {
                    questionItem.classList.remove('survey-question-item--error');
                }
                if (document.querySelectorAll('.survey-question-item--error').length === 0) {
                    showSurveySectionValidationError('');
                }
                input.removeEventListener('input', clearHandler);
                input.removeEventListener('change', clearHandler);
            };
            input.addEventListener('input', clearHandler);
            input.addEventListener('change', clearHandler);
        }
    });

    if (!valid) {
        showSurveySectionValidationError(
            missingCount === 1
                ? 'Please answer the required question highlighted below before continuing.'
                : `Please answer all ${missingCount} required questions highlighted below before continuing.`
        );
        const targetToScroll = firstUnansweredItem || firstUnansweredInput;
        if (targetToScroll) {
            targetToScroll.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        if (firstUnansweredInput) {
            try {
                firstUnansweredInput.focus({ preventScroll: true });
            } catch (e) {
                firstUnansweredInput.focus();
            }
        }
    }

    return { valid };
}

function validateAllVisitedRequiredAnswers(categories) {
    const visitedIndices = Array.from(new Set(surveyRespondSession.history || [0]));
    for (const idx of visitedIndices) {
        const cat = categories[idx];
        if (!cat || !Array.isArray(cat.questions)) continue;
        for (const question of cat.questions) {
            if (!isAlumniSurveyQuestionRequired(question)) continue;
            const qId = Number(question.id || 0) || question.id;
            const ans = surveyRespondSession.answers[qId];
            let hasAnswer = false;
            if (question.type === 'image') {
                hasAnswer = Boolean(ans?.file);
            } else if (question.type === 'checkbox') {
                hasAnswer = Array.isArray(ans?.choice_ids) && ans.choice_ids.length > 0;
            } else if (question.type === 'multiple_choice') {
                hasAnswer = Boolean(ans?.choice_id && String(ans.choice_id).trim() !== '');
            } else {
                hasAnswer = Boolean(ans?.answer_text && String(ans.answer_text).trim() !== '');
            }
            if (!hasAnswer) {
                return {
                    valid: false,
                    categoryIndex: idx,
                    questionText: question.text || 'Required question',
                };
            }
        }
    }
    return { valid: true };
}

function surveyRespondNextOrSubmit(surveyId) {
    const survey = currentSurveys.find((item) => Number(item.id) === Number(surveyId));
    if (!survey) return;

    const categories = getSurveyCategoryGroups(survey);
    const totalCategories = categories.length;
    const currentCatIndex = surveyRespondSession.currentCatIndex;
    const currentCategory = categories[currentCatIndex];

    const formLocked = Boolean(survey.alreadyResponded) || !Boolean(survey.isAcceptingResponses);
    if (!formLocked) {
        const validation = validateCategoryAnswers(surveyId, currentCategory);
        if (!validation.valid) {
            return;
        }
        saveCurrentCategoryAnswers(surveyId, currentCategory);
    }

    // Check branching logic from multiple choice questions in current category
    let nextTargetCatIndex = null;
    let shouldSubmitImmediately = false;

    if (currentCategory && Array.isArray(currentCategory.questions)) {
        for (const question of currentCategory.questions) {
            if (question.type === 'multiple_choice' && question.logic?.enabled && Array.isArray(question.logic.rules)) {
                const answer = surveyRespondSession.answers[question.id];
                if (answer && answer.choice_id) {
                    const choiceIdx = (question.choices || []).findIndex(c => Number(c.id) === Number(answer.choice_id));
                    const rule = question.logic.rules.find(r => Number(r.optionIndex) === Number(choiceIdx));
                    if (rule) {
                        if (rule.action === 'submit') {
                            shouldSubmitImmediately = true;
                            break;
                        } else if (rule.action === 'go_to_section') {
                            let targetIdx = -1;
                            if (rule.targetCatId) {
                                targetIdx = categories.findIndex(c =>
                                    String(c.id) === String(rule.targetCatId) ||
                                    (c.id && Number(c.id) === Number(rule.targetCatId))
                                );
                            }
                            if (targetIdx === -1 && rule.targetCatIndex !== null && rule.targetCatIndex !== undefined) {
                                if (rule.targetCatIndex >= 0 && rule.targetCatIndex < categories.length) {
                                    targetIdx = Number(rule.targetCatIndex);
                                }
                            }
                            if (targetIdx !== -1) {
                                nextTargetCatIndex = targetIdx;
                                break;
                            }
                        }
                    }
                }
            }
        }
    }

    if (shouldSubmitImmediately) {
        if (!formLocked) {
            pruneDivergentAnswers(categories);
            const visitedCheck = validateAllVisitedRequiredAnswers(categories);
            if (!visitedCheck.valid) {
                surveyRespondSession.currentCatIndex = visitedCheck.categoryIndex;
                renderSurveyDetailForm('alumniSurveyDetailMount', survey);
                validateCategoryAnswers(surveyId, categories[visitedCheck.categoryIndex]);
                return;
            }
            promptSubmitSurveyConfirmation(surveyId);
        }
        return;
    }

    if (nextTargetCatIndex !== null) {
        surveyRespondSession.currentCatIndex = nextTargetCatIndex;
        surveyRespondSession.history.push(nextTargetCatIndex);
        pruneDivergentAnswers(categories);
        renderSurveyDetailForm('alumniSurveyDetailMount', survey);
        window.scrollTo({ top: 0, behavior: 'smooth' });
        return;
    }

    if (currentCatIndex < totalCategories - 1) {
        const nextIdx = currentCatIndex + 1;
        surveyRespondSession.currentCatIndex = nextIdx;
        surveyRespondSession.history.push(nextIdx);
        pruneDivergentAnswers(categories);
        renderSurveyDetailForm('alumniSurveyDetailMount', survey);
        window.scrollTo({ top: 0, behavior: 'smooth' });
        return;
    }

    // Final step: submit
    if (!formLocked) {
        pruneDivergentAnswers(categories);
        const visitedCheck = validateAllVisitedRequiredAnswers(categories);
        if (!visitedCheck.valid) {
            surveyRespondSession.currentCatIndex = visitedCheck.categoryIndex;
            renderSurveyDetailForm('alumniSurveyDetailMount', survey);
            validateCategoryAnswers(surveyId, categories[visitedCheck.categoryIndex]);
            return;
        }
        promptSubmitSurveyConfirmation(surveyId);
    }
}

function surveyRespondGoBack(surveyId) {
    const survey = currentSurveys.find((item) => Number(item.id) === Number(surveyId));
    if (!survey) return;

    if (surveyRespondSession.history.length > 1) {
        const categories = getSurveyCategoryGroups(survey);
        const currentCategory = categories[surveyRespondSession.currentCatIndex];
        saveCurrentCategoryAnswers(surveyId, currentCategory);
        surveyRespondSession.history.pop();
        surveyRespondSession.currentCatIndex = surveyRespondSession.history[surveyRespondSession.history.length - 1];
        pruneDivergentAnswers(categories);
        renderSurveyDetailForm('alumniSurveyDetailMount', survey);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }
}

function renderSurveyAnswerInput(surveyId, question, disabled = false) {
    const questionId = Number(question.id || 0) || question.id;
    const type = String(question.type || 'text');
    const inputName = `survey_${surveyId}_question_${questionId}`;
    const disabledAttr = disabled ? ' disabled' : '';

    if (type === 'checkbox') {
        const choices = Array.isArray(question.choices) && question.choices.length > 0
            ? question.choices
            : (Array.isArray(question.options) ? question.options.map((opt, idx) => ({ id: idx + 1, text: opt })) : []);
        return `
            <div data-survey-id="${surveyId}" data-question-id="${questionId}" data-question-type="checkbox" class="survey-answer-input survey-checkbox-group" style="display:flex;flex-direction:column;gap:8px;padding:4px 0;">
                ${choices.map((choice) => `
                    <label style="display:flex;align-items:center;gap:10px;padding:9px 12px;border:1px solid #cbd5e1;border-radius:9px;background:#ffffff;cursor:pointer;font-size:13.5px;color:#0f172a;">
                        <input type="checkbox" name="${inputName}[]" value="${choice.id}" style="width:17px;height:17px;accent-color:#1b365d;cursor:pointer;flex-shrink:0;"${disabledAttr}>
                        <span>${escapeHtml(choice.text || '')}</span>
                    </label>
                `).join('')}
            </div>
        `;
    }

    if (type === 'multiple_choice') {
        const choices = Array.isArray(question.choices) && question.choices.length > 0
            ? question.choices
            : (Array.isArray(question.options) ? question.options.map((opt, idx) => ({ id: idx + 1, text: opt })) : []);
        return `
            <select data-survey-id="${surveyId}" data-question-id="${questionId}" data-question-type="${escapeHtml(type)}" class="survey-answer-input"${disabledAttr}>
                <option value="">Select an answer</option>
                ${choices.map((choice) => `
                    <option value="${choice.id}">${escapeHtml(choice.text || '')}</option>
                `).join('')}
            </select>
        `;
    }

    if (type === 'rating') {
        const rMin = question.ratingMin ?? 1;
        const rMax = question.ratingMax ?? 5;
        const rMinLabel = question.ratingMinLabel || '';
        const rMaxLabel = question.ratingMaxLabel || '';
        let optionsHtml = '<option value="">Select a rating</option>';
        for (let rv = rMin; rv <= rMax; rv++) {
            let label = String(rv);
            if (rv === rMin && rMinLabel) label += ` - ${rMinLabel}`;
            else if (rv === rMax && rMaxLabel) label += ` - ${rMaxLabel}`;
            optionsHtml += `<option value="${rv}">${escapeHtml(label)}</option>`;
        }
        return `
            <select data-survey-id="${surveyId}" data-question-id="${questionId}" data-question-type="${escapeHtml(type)}" class="survey-answer-input"${disabledAttr}>
                ${optionsHtml}
            </select>
        `;
    }

    if (type === 'image') {
        return `
            <input name="${inputName}" data-survey-id="${surveyId}" data-question-id="${questionId}" data-question-type="${escapeHtml(type)}" class="survey-answer-input" type="file" accept="image/jpeg,image/png"${disabledAttr}>
        `;
    }

    const qTextAttr = escapeHtml(question.question_text || question.text || '');
    const aKeyAttr = escapeHtml(question.analytics_key || question.analyticsKey || '');
    return `
        <textarea name="${inputName}" data-survey-id="${surveyId}" data-question-id="${questionId}" data-question-type="${escapeHtml(type)}" data-question-text="${qTextAttr}" data-analytics-key="${aKeyAttr}" class="survey-answer-input survey-answer-text" placeholder="Type your answer here..."${disabledAttr}></textarea>
    `;
}

let pendingAlumniSurveySubmitId = null;

function doesCurrentSurveyReportEmployed(survey) {
    const categories = getSurveyCategoryGroups(survey);
    for (const cat of categories) {
        for (const q of (cat.questions || [])) {
            const key = String(q.analyticsKey || q.analytics_key || '').toLowerCase();
            const qText = String(q.text || '').toLowerCase();
            const isEmpQ = key === 'employment_status' || qText.includes('employment status');
            if (!isEmpQ) continue;
            const ans = surveyRespondSession.answers[q.id];
            if (!ans) continue;
            let raw = '';
            if (ans.choice_id !== undefined && ans.choice_id !== null) {
                const choice = (q.choices || []).find((c) => Number(c.id) === Number(ans.choice_id));
                raw = choice ? String(choice.text || '') : '';
            } else if (ans.answer_text) {
                raw = String(ans.answer_text);
            }
            const norm = raw.toLowerCase();
            if (!norm || norm.includes('unemployed') || norm.includes('not employed') || norm.includes('never employed') || norm.includes('jobless')) {
                return false;
            }
            if (norm.includes('employed') || norm.includes('self-employed') || norm.includes('self employed') || norm.includes('freelanc') || norm.includes('business owner') || norm.includes('entrepreneur')) {
                return true;
            }
        }
    }
    return false;
}

function promptSubmitSurveyConfirmation(surveyId) {
    const survey = currentSurveys.find((item) => Number(item.id) === Number(surveyId));
    if (!survey) return;

    const categories = getSurveyCategoryGroups(survey);
    const currentCategory = categories[surveyRespondSession.currentCatIndex];
    if (!survey.alreadyResponded && survey.isAcceptingResponses) {
        const validation = validateCategoryAnswers(surveyId, currentCategory);
        if (!validation.valid) {
            return;
        }
    }
    saveCurrentCategoryAnswers(surveyId, currentCategory);
    pruneDivergentAnswers(categories);

    pendingAlumniSurveySubmitId = surveyId;

    // Count how many answered questions
    let answeredCount = 0;
    let totalQuestions = 0;
    const visitedCatIndices = new Set(surveyRespondSession.history);
    categories.forEach((cat, idx) => {
        if (visitedCatIndices.has(idx)) {
            (cat.questions || []).forEach((q) => {
                totalQuestions++;
                const ans = surveyRespondSession.answers[q.id];
                if (ans && (ans.file || (ans.choice_id !== undefined && ans.choice_id !== null) || (ans.answer_text && String(ans.answer_text).trim() !== ''))) {
                    answeredCount++;
                }
            });
        }
    });

    const modal = document.getElementById('confirmSubmitSurveyModal');
    if (modal) {
        const titleEl = document.getElementById('confirmSubmitSurveyTitle');
        const countEl = document.getElementById('confirmSubmitAnswersCount');
        const consentCb = document.getElementById('surveyPrivacyConsentCheckbox');
        const consentErr = document.getElementById('surveyPrivacyConsentError');
        const confirmBtn = document.getElementById('confirmSubmitSurveyButton');
        const proofBox = document.getElementById('employmentProofUploadBox');
        const proofInput = document.getElementById('employmentProofFileInput');
        const proofErr = document.getElementById('employmentProofError');
        const needsProof = doesCurrentSurveyReportEmployed(survey);
        if (proofBox) {
            proofBox.style.display = needsProof ? 'block' : 'none';
            if (proofInput) proofInput.value = '';
            if (proofErr) {
                proofErr.style.display = 'none';
                proofErr.textContent = '';
            }
        }
        if (titleEl) titleEl.textContent = survey.title || 'Untitled Survey';
        if (countEl) countEl.textContent = `${answeredCount} of ${totalQuestions} question${totalQuestions === 1 ? '' : 's'} answered`;
        if (consentCb) {
            consentCb.checked = false;
            if (consentErr) consentErr.style.display = 'none';
            if (confirmBtn) confirmBtn.disabled = true;
            if (!consentCb.dataset.consentBound) {
                consentCb.dataset.consentBound = '1';
                consentCb.addEventListener('change', () => {
                    const btn = document.getElementById('confirmSubmitSurveyButton');
                    const err = document.getElementById('surveyPrivacyConsentError');
                    if (btn) btn.disabled = !consentCb.checked;
                    if (err && consentCb.checked) err.style.display = 'none';
                });
            }
        }
        modal.style.display = 'flex';
        return;
    }

    // Centralized confirmation dialog fallback
    ensureAlumniActionConfirm().then(async (ac) => {
        if (!ac) return;
        const confirmed = await ac.medium({
            title: 'Submit Survey Response?',
            message: `By submitting your answers for "${survey.title || 'this survey'}", you confirm your RA 10173 Data Privacy informed consent for USTP alumni tracer analysis.`,
            record: survey.title || 'Alumni Survey',
            consequence: 'Once submitted, your answers will be officially recorded and cannot be edited.',
            confirmText: 'I Consent & Submit Survey',
            icon: 'fa-paper-plane'
        });
        if (confirmed) {
            submitAlumniSurvey(surveyId, true);
        }
    });
}

function closeConfirmSubmitModal() {
    const modal = document.getElementById('confirmSubmitSurveyModal');
    if (modal) {
        modal.style.display = 'none';
    }
    pendingAlumniSurveySubmitId = null;
}

async function executeSubmitAlumniSurvey() {
    if (!pendingAlumniSurveySubmitId) return;
    const sid = pendingAlumniSurveySubmitId;

    const consentCb = document.getElementById('surveyPrivacyConsentCheckbox');
    const consentErr = document.getElementById('surveyPrivacyConsentError');
    if (consentCb && !consentCb.checked) {
        if (consentErr) consentErr.style.display = 'block';
        consentCb.focus();
        return;
    }

    const activeSurvey = currentSurveys.find((item) => Number(item.id) === Number(sid));
    const proofBox = document.getElementById('employmentProofUploadBox');
    const proofInput = document.getElementById('employmentProofFileInput');
    const proofErr = document.getElementById('employmentProofError');
    let proofFile = null;
    if (activeSurvey && proofBox && proofBox.style.display !== 'none') {
        proofFile = proofInput?.files?.[0] || null;
        if (!proofFile) {
            if (proofErr) {
                proofErr.textContent = 'Please attach your Company ID or Certificate of Employment (JPG, PNG, or PDF, max 5 MB).';
                proofErr.style.display = 'block';
            }
            proofInput?.focus();
            return;
        }
        if (!['image/jpeg', 'image/png', 'application/pdf'].includes(proofFile.type)) {
            if (proofErr) {
                proofErr.textContent = 'Only JPG, PNG, or PDF files are accepted.';
                proofErr.style.display = 'block';
            }
            return;
        }
        if (proofFile.size > 5 * 1024 * 1024) {
            if (proofErr) {
                proofErr.textContent = 'File must be 5 MB or smaller.';
                proofErr.style.display = 'block';
            }
            return;
        }
        if (proofErr) proofErr.style.display = 'none';
    }

    const submitBtn = document.getElementById('confirmSubmitSurveyButton');
    const cancelBtn = document.getElementById('confirmSubmitCancelButton');
    const originalBtnHtml = submitBtn ? submitBtn.innerHTML : '';

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting…';
    }
    if (cancelBtn) {
        cancelBtn.disabled = true;
    }

    try {
        await submitAlumniSurvey(sid, true, proofFile);
    } finally {
        closeConfirmSubmitModal();
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalBtnHtml;
        }
        if (cancelBtn) {
            cancelBtn.disabled = false;
        }
    }
}

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        const modal = document.getElementById('confirmSubmitSurveyModal');
        if (modal && modal.style.display !== 'none') {
            closeConfirmSubmitModal();
        }
    }
});

async function submitAlumniSurvey(surveyId, privacyConsentAccepted = false, employmentProofFile = null) {
    const survey = currentSurveys.find((item) => Number(item.id) === Number(surveyId));
    if (!survey) {
        alert('Unable to find the selected survey.');
        return;
    }

    if (survey.alreadyResponded && !survey.allowMultipleResponses) {
        alert('You already submitted this survey. Multiple responses are not allowed.');
        return;
    }

    if (!survey.isAcceptingResponses) {
        alert('This survey is not accepting responses right now.');
        return;
    }

    const categories = getSurveyCategoryGroups(survey);
    const currentCategory = categories[surveyRespondSession.currentCatIndex];
    if (!survey.alreadyResponded && survey.isAcceptingResponses) {
        const validation = validateCategoryAnswers(surveyId, currentCategory);
        if (!validation.valid) {
            return;
        }
    }
    saveCurrentCategoryAnswers(surveyId, currentCategory);
    pruneDivergentAnswers(categories);

    // Collect active visited questions
    const visitedCatIndices = new Set(surveyRespondSession.history);
    const visitedQuestions = new Set();
    categories.forEach((cat, idx) => {
        if (visitedCatIndices.has(idx)) {
            (cat.questions || []).forEach(q => {
                visitedQuestions.add(Number(q.id));
                visitedQuestions.add(String(q.id));
            });
        }
    });

    const answers = [];
    const formData = new FormData();

    // Iterate through ALL questions in the entire survey so skipped questions are explicitly included with null values
    categories.forEach((cat) => {
        (cat.questions || []).forEach((question) => {
            const qId = Number(question.id || 0) || question.id;
            const isVisited = visitedQuestions.has(Number(qId)) || visitedQuestions.has(String(qId));
            const ans = isVisited ? surveyRespondSession.answers[qId] : null;

            if (ans && ans.file) {
                formData.append(`answer_image_${qId}`, ans.file);
                answers.push({
                    question_id: qId,
                    choice_id: null,
                    answer_text: '',
                });
            } else if (ans && Array.isArray(ans.choice_ids) && ans.choice_ids.length > 0) {
                answers.push({
                    question_id: qId,
                    choice_ids: ans.choice_ids,
                    choice_id: null,
                    answer_text: null,
                });
            } else if (ans && ans.choice_id !== undefined && ans.choice_id !== null) {
                answers.push({
                    question_id: qId,
                    choice_id: ans.choice_id,
                    answer_text: null,
                });
            } else if (ans && ans.answer_text !== undefined && ans.answer_text !== '') {
                answers.push({
                    question_id: qId,
                    choice_id: null,
                    answer_text: ans.answer_text,
                });
            } else {
                // Stored as null for skipped questions
                answers.push({
                    question_id: qId,
                    choice_id: null,
                    answer_text: null,
                });
            }
        });
    });

    const hasAnyValidAnswer = answers.some(a => a.choice_id !== null || (Array.isArray(a.choice_ids) && a.choice_ids.length > 0) || (a.answer_text !== null && a.answer_text !== '') || formData.has(`answer_image_${a.question_id}`));
    if (!hasAnyValidAnswer) {
        alert('Please answer at least one question before submitting.');
        return;
    }

    formData.append('answers', JSON.stringify(answers));
    if (employmentProofFile) {
        formData.append('employment_proof', employmentProofFile);
    }
    const consentCb = document.getElementById('surveyPrivacyConsentCheckbox');
    const hasConsent = Boolean(privacyConsentAccepted || (consentCb && consentCb.checked));
    formData.append('privacy_consent', hasConsent ? '1' : '0');

    try {
        const response = await fetch(getSurveySubmitUrl(surveyId), {
            method: 'POST',
            credentials: 'same-origin',
            body: formData,
        });

        const result = await response.json();
        if (!response.ok || !result.success) {
            alert(result.message || 'Unable to submit your answers right now.');
            return;
        }

        alert('Your survey response has been submitted. Thank you!');

        survey.alreadyResponded = true;
        survey.responseCount = Number(survey.responseCount || 0) + 1;
        const remainingPending = getPendingUnansweredSurveys(currentSurveys);
        updateSurveyMenuNotification(remainingPending.length > 0, remainingPending.length);

        const updatedSurvey = survey;

        const detailMount = document.getElementById('alumniSurveyDetailMount');
        if (detailMount) {
            renderSurveyDetailForm('alumniSurveyDetailMount', updatedSurvey);
            setTimeout(async () => {
                try {
                    if (window.AppCache) window.AppCache.invalidate(['surveys']);
                    currentSurveys = await loadSurveyState(true);
                } catch (err) {
                    console.error('Failed to reload survey state:', err);
                }
                window.location.href = 'Surveys.html';
            }, 1500);
            return;
        }

        renderSurveyCards('alumniSurveysGrid', currentSurveys);
        const mainSurveyPreview = document.getElementById('mainSurveyPreview');
        if (mainSurveyPreview) {
            renderSurveyCards('mainSurveyPreview', currentSurveys, 2);
        }
    } catch (error) {
        alert('Unable to submit your answers right now.');
    }
}

let currentSurveys = [];

function updateMainStats(stats, events, news, surveys) {
    const totalEvents = document.getElementById('statTotalEvents');
    const statUpcoming = document.getElementById('statUpcomingEvents');
    const statNews = document.getElementById('statNewsCount');
    const statSurveys = document.getElementById('statSurveyCount');

    if (totalEvents) totalEvents.textContent = String(stats.total ?? events.length ?? 0);
    if (statUpcoming) statUpcoming.textContent = String(stats.upcoming ?? 0);
    if (statNews) statNews.textContent = String(news.length);
    if (statSurveys) statSurveys.textContent = String(surveys.length);
}

function updateHeroHighlight(events, news) {
    const nextEventTitle = document.getElementById('nextEventTitle');
    const nextEventMeta = document.getElementById('nextEventMeta');
    const latestUpdateTitle = document.getElementById('latestUpdateTitle');
    const latestUpdateMeta = document.getElementById('latestUpdateMeta');

    const firstEvent = events[0];
    if (firstEvent && nextEventTitle && nextEventMeta) {
        const iso = firstEvent.datetime || (firstEvent.date && firstEvent.time ? `${firstEvent.date}T${firstEvent.time}` : firstEvent.date);
        nextEventTitle.textContent = firstEvent.name || 'Upcoming event';
        nextEventMeta.textContent = `${formatRelativeLabel(iso)} • ${firstEvent.location || 'Location to follow'}`;
    }

    const firstNews = news[0];
    if (firstNews && latestUpdateTitle && latestUpdateMeta) {
        latestUpdateTitle.textContent = firstNews.title || 'Latest staff update';
        latestUpdateMeta.textContent = `${firstNews.category || 'general'} • ${formatDateTime(firstNews.created_at || '')}`;
    }
}

async function bootstrapAlumniUi() {
    const sk = window.SkeletonLoader;
    const cache = window.AppCache;
    const cachedDisplay = cache ? cache.getPeekForRole('alumni', 'display') : null;
    if (cachedDisplay) {
        injectAlumniUser(cachedDisplay);
    } else if (sk) {
        sk.setElementsLoading(['[data-alumni-user-name]', '#welcomeName'], true, '108px');
        sk.setElementsLoading(['[data-alumni-user-role]'], true, '64px', '0.85em');
    }

    const isLazyNewsPage = isAlumniNewsLazyPage();
    const needsEvents = Boolean(
        document.getElementById('mainEventsPreview') ||
        document.getElementById('alumniEventsGrid') ||
        document.getElementById('alumniCalendarGrid') ||
        document.getElementById('alumniEventAnnouncementsGrid') ||
        document.getElementById('statTotalEvents') ||
        document.getElementById('alumniNewsGrid')
    );
    const needsStats = Boolean(
        document.getElementById('statTotalEvents') ||
        document.getElementById('statUpcomingEvents')
    );
    const needsNews = Boolean(
        isLazyNewsPage ||
        document.getElementById('mainNewsPreview') ||
        document.getElementById('alumniNewsGrid') ||
        document.getElementById('latestUpdateTitle') ||
        document.getElementById('statNewsCount')
    );

    if (sk) {
        const hasEvents = cache && cache.get('events') !== null;
        const hasNews = !isLazyNewsPage && cache && cache.get('news') !== null;
        if (!hasEvents || !hasNews) {
            sk.setStatLoading(['statTotalEvents', 'statUpcomingEvents', 'statNewsCount', 'statSurveyCount'], true, '44px');
            sk.setStatLoading(['nextEventTitle', 'latestUpdateTitle'], true, '160px');
            sk.setStatLoading(['nextEventMeta', 'latestUpdateMeta'], true, '120px');
        }
        if (!hasEvents && document.getElementById('mainEventsPreview')) sk.mount('mainEventsPreview', sk.cards(3, { variant: 'event' }));
        if (!hasNews && document.getElementById('mainNewsPreview')) sk.mount('mainNewsPreview', sk.cards(3, { variant: 'generic' }));
        if (document.getElementById('mainSurveyPreview')) sk.mount('mainSurveyPreview', sk.cards(2, { variant: 'survey' }));
        if (!hasEvents && document.getElementById('alumniEventsGrid')) sk.mount('alumniEventsGrid', sk.cards(6, { variant: 'event' }));
        if (!hasEvents && document.getElementById('alumniCalendarGrid')) {
            sk.setStatLoading('alumniCalMonthLabel', true, '150px');
            sk.mount('alumniCalendarGrid', sk.calendarGrid(14));
            if (document.getElementById('alumniCalAgendaList')) {
                sk.mount('alumniCalAgendaList', sk.cards(3, { variant: 'event' }));
            }
        }
        if (document.getElementById('alumniNewsGrid')) {
            if (isLazyNewsPage) {
                const gridEl = document.getElementById('alumniNewsGrid');
                gridEl.setAttribute('aria-busy', 'true');
                gridEl.innerHTML = buildNewsSkeletonPlaceholders(3);
            } else if (!hasNews) {
                sk.mount('alumniNewsGrid', sk.feedPosts(3));
            }
        }
        if (document.getElementById('alumniSurveysGrid')) sk.mount('alumniSurveysGrid', sk.cards(4, { variant: 'survey' }));
    }

    const user = await requireAlumni();
    if (!user) return;

    currentAlumniUser = user;
    injectAlumniUser(user);

    let eventsError = null;
    let newsError = null;
    let surveysError = null;
    let newsPagination = null;

    const [events, stats, news, surveys] = await Promise.all([
        needsEvents ? loadEventsData().catch((err) => { eventsError = err; return []; }) : Promise.resolve([]),
        needsStats ? loadEventStatistics().catch(() => ({ total: 0, upcoming: 0, past: 0 })) : Promise.resolve({ total: 0, upcoming: 0, past: 0 }),
        needsNews
            ? (isLazyNewsPage
                ? fetchAlumniNewsPage({ limit: alumniNewsLazyState.pageSize })
                    .then((res) => {
                        newsPagination = res.pagination;
                        return res.news;
                    })
                    .catch((err) => { newsError = err; return []; })
                : loadNewsData().catch((err) => { newsError = err; return []; }))
            : Promise.resolve([]),
        loadSurveyState().catch((err) => { surveysError = err; return []; }),
    ]);

    currentSurveys = surveys;

    // Check for open unanswered surveys: notification persists until answered or closed
    const pendingSurveys = getPendingUnansweredSurveys(surveys);
    updateSurveyMenuNotification(pendingSurveys.length > 0, pendingSurveys.length);
    if (cache) {
        cache.set('pending_surveys_badge', { count: pendingSurveys.length }, 5 * 60 * 1000);
    }

    if (sk) {
        sk.setStatLoading(['statTotalEvents', 'statUpcomingEvents', 'statNewsCount', 'statSurveyCount', 'nextEventTitle', 'nextEventMeta', 'latestUpdateTitle', 'latestUpdateMeta', 'alumniCalMonthLabel'], false);
    }

    updateMainStats(stats, events, news, surveys);
    updateHeroHighlight(events, news);

    window.__alumniEventsList = Array.isArray(events) ? events : [];

    if (eventsError && sk) {
        if (document.getElementById('mainEventsPreview')) {
            sk.showError('mainEventsPreview', { title: 'Unable to load events', message: 'Failed to retrieve upcoming events.', onRetry: bootstrapAlumniUi });
        }
        if (document.getElementById('alumniEventsGrid')) {
            sk.showError('alumniEventsGrid', { title: 'Unable to load events', message: 'Failed to retrieve events from the server.', onRetry: bootstrapAlumniUi });
        }
        if (document.getElementById('alumniCalAgendaList')) {
            sk.showError('alumniCalAgendaList', { title: 'Unable to load events', message: 'Failed to retrieve events from the server.', onRetry: bootstrapAlumniUi });
        }
    } else {
        renderEventCards('mainEventsPreview', events.filter((event) => {
            const iso = event.datetime || (event.date && event.time ? `${event.date}T${event.time}` : event.date);
            const date = new Date(iso);
            return !Number.isNaN(date.getTime()) && date.getTime() >= Date.now();
        }), 3);
        renderEventCards('alumniEventsGrid', events);
        if (document.getElementById('alumniCalendarGrid')) {
            initAlumniEventsCalendar(events);
        }
        if (document.getElementById('alumniEventAnnouncementsGrid')) {
            renderAlumniEventAnnouncements(events, feedSearchQuery || '');
        }
    }

    if (newsError) {
        if (sk && document.getElementById('mainNewsPreview')) {
            sk.showError('mainNewsPreview', { title: 'Unable to load news', message: 'Failed to retrieve latest updates.', onRetry: bootstrapAlumniUi });
        }
        if (document.getElementById('alumniNewsGrid')) {
            if (sk) {
                sk.showError('alumniNewsGrid', { title: 'Unable to load news feed', message: 'Failed to retrieve news posts from the server.', onRetry: bootstrapAlumniUi });
            } else {
                const gridEl = document.getElementById('alumniNewsGrid');
                gridEl.innerHTML = `
                    <div class="news-lazy-error" role="alert">
                        <div class="news-lazy-error-copy">
                            <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
                            <span>Unable to load the news feed right now. Please try again.</span>
                        </div>
                        <button type="button" class="news-lazy-retry-btn" onclick="bootstrapAlumniUi()">
                            <i class="fas fa-rotate-right" aria-hidden="true"></i>
                            <span>Retry</span>
                        </button>
                    </div>
                `;
            }
        }
    } else {
        renderNewsCards('mainNewsPreview', news, 3);
        if (document.getElementById('alumniNewsGrid')) {
            initNewsFeed(news, newsPagination);
            initFeedWidgets(user, events, surveys, news);
        } else {
            renderNewsCards('alumniNewsGrid', news);
        }
    }

    if (surveysError && sk) {
        if (document.getElementById('mainSurveyPreview')) {
            sk.showError('mainSurveyPreview', { title: 'Unable to load surveys', message: 'Failed to retrieve available surveys.', onRetry: bootstrapAlumniUi });
        }
        if (document.getElementById('alumniSurveysGrid')) {
            sk.showError('alumniSurveysGrid', { title: 'Unable to load surveys', message: 'Failed to retrieve surveys from the server.', onRetry: bootstrapAlumniUi });
        }
    } else {
        renderSurveyCards('mainSurveyPreview', surveys, 2);
        renderSurveyCards('alumniSurveysGrid', surveys);
    }

    if (sk) {
        ['mainEventsPreview', 'mainNewsPreview', 'mainSurveyPreview', 'alumniEventsGrid', 'alumniNewsGrid', 'alumniSurveysGrid'].forEach((id) => {
            const el = document.getElementById(id);
            if (el) {
                el.removeAttribute('aria-busy');
                el.classList.add('sk-fade-in');
            }
        });
    }
}

async function bootstrapSurveyRespondPage() {
    const sk = window.SkeletonLoader;
    const cache = window.AppCache;
    const mount = document.getElementById('alumniSurveyDetailMount');
    const pageTitle = document.getElementById('surveyRespondPageTitle');
    const pageSub = document.getElementById('surveyRespondPageSubtitle');
    const cachedDisplay = cache ? cache.getPeekForRole('alumni', 'display') : null;

    if (cachedDisplay) {
        injectAlumniUser(cachedDisplay);
    } else if (sk) {
        sk.setElementsLoading(['[data-alumni-user-name]', '#welcomeName'], true, '108px');
        sk.setElementsLoading(['[data-alumni-user-role]'], true, '64px', '0.85em');
    }

    if (sk) {
        if (mount) sk.mount(mount, sk.responseDetail(4));
        if (pageTitle) sk.setStatLoading(pageTitle, true, '220px');
        if (pageSub) sk.setStatLoading(pageSub, true, '320px');
    }

    const user = await requireAlumni();
    if (!user) return;

    currentAlumniUser = user;
    injectAlumniUser(user);

    const params = new URLSearchParams(window.location.search);
    const rawId = params.get('id');
    const surveyId = rawId !== null && rawId !== '' ? Number(rawId) : NaN;

    let surveys = [];
    let loadError = null;
    try {
        surveys = await loadSurveyState();
    } catch (error) {
        loadError = error;
        surveys = [];
    }
    currentSurveys = surveys;

    if (sk) {
        if (pageTitle) sk.setStatLoading(pageTitle, false);
        if (pageSub) sk.setStatLoading(pageSub, false);
    }

    if (loadError) {
        if (pageTitle) pageTitle.textContent = 'Survey';
        if (pageSub) pageSub.textContent = 'Unable to load survey details.';
        if (mount && sk) {
            sk.showError(mount, {
                title: 'Unable to load survey',
                message: 'Could not retrieve the survey questions. Please try again.',
                onRetry: bootstrapSurveyRespondPage
            });
        }
        return;
    }

    const pendingSurveys = getPendingUnansweredSurveys(surveys);
    updateSurveyMenuNotification(pendingSurveys.length > 0, pendingSurveys.length);

    if (!Number.isFinite(surveyId) || surveyId <= 0) {
        if (mount) {
            mount.innerHTML = createEmptyState('fa-circle-exclamation', 'Invalid link', 'Open a survey from the Surveys page using Respond.');
        }
        if (pageTitle) pageTitle.textContent = 'Survey';
        if (pageSub) pageSub.textContent = 'Missing or invalid survey id.';
        return;
    }

    const survey = surveys.find((item) => Number(item.id) === surveyId);
    if (!survey) {
        if (mount) {
            mount.innerHTML = createEmptyState('fa-clipboard-question', 'Survey not found', 'It may have been removed. Return to the survey list and choose another.');
        }
        if (pageTitle) pageTitle.textContent = 'Survey not found';
        if (pageSub) pageSub.textContent = 'This survey is no longer available.';
        return;
    }

    renderSurveyDetailForm('alumniSurveyDetailMount', survey);
    if (mount) {
        mount.removeAttribute('aria-busy');
        mount.classList.add('sk-fade-in');
    }
}

/* Fit [data-fit-viewport] panels to the remaining screen height (max-height only) */
function fitPanelsToViewport() {
    document.querySelectorAll('[data-fit-viewport]').forEach((panel) => {
        panel.style.maxHeight = '';
        if (getComputedStyle(panel).overflowY === 'visible') return;

        const container = panel.closest('.alumni-content');
        const bottomPad = container ? parseFloat(getComputedStyle(container).paddingBottom) || 0 : 0;
        const top = panel.getBoundingClientRect().top + window.scrollY;
        const available = window.innerHeight - top - bottomPad;

        panel.style.maxHeight = `${Math.max(240, Math.floor(available))}px`;
    });
}

window.addEventListener('resize', fitPanelsToViewport);
window.addEventListener('load', fitPanelsToViewport);

document.addEventListener('DOMContentLoaded', () => {
    fitPanelsToViewport();
    if (document.getElementById('alumniSurveyDetailMount')) {
        void bootstrapSurveyRespondPage();
        return;
    }
    void bootstrapAlumniUi();
});

// Periodic background check every 30 seconds (only while tab is visible) and on tab refocus
setInterval(() => {
    if (document.visibilityState === 'visible') {
        void pollSurveyNotifications();
    }
}, 30000);
document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
        void pollSurveyNotifications();
    }
});


/* ==========================================================================
   Shared Alumni Event Helpers, Event Details Modal, Interactive Calendar,
   and News Page Event Announcements Section
   ========================================================================== */

function getAlumniEventDateParts(event) {
    const rawDate = String(event?.date || '').trim();
    const rawTime = String(event?.time || '').trim();
    const iso = event?.datetime || (rawDate && rawTime ? `${rawDate}T${rawTime}` : rawDate);
    const dateKeyMatch = rawDate.match(/^(\d{4})-(\d{2})-(\d{2})/) || String(iso || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
    const dateKey = dateKeyMatch ? `${dateKeyMatch[1]}-${dateKeyMatch[2]}-${dateKeyMatch[3]}` : '';
    const parsed = iso ? new Date(iso) : null;
    const validDate = parsed && !Number.isNaN(parsed.getTime()) ? parsed : null;
    return { dateKey, iso, validDate, rawTime };
}

function getAlumniEventStatusMeta(event) {
    const raw = String(event?.status || '').trim();
    const lower = raw.toLowerCase();
    if (lower.includes('cancel')) {
        return { label: 'Cancelled', cls: 'is-cancelled', isPast: true };
    }
    const { validDate } = getAlumniEventDateParts(event);
    const now = Date.now();
    if (lower === 'ongoing') {
        return { label: 'Ongoing', cls: 'is-ongoing', isPast: false };
    }
    if (lower === 'completed') {
        return { label: 'Completed', cls: 'is-past', isPast: true };
    }
    if (validDate) {
        const startMs = validDate.getTime();
        let endMs = startMs + 3 * 60 * 60 * 1000;
        const rawEnd = String(event?.time_end || event?.end_time || '').trim();
        const dateOnly = String(event?.date || event?.Date || '').match(/^(\d{4}-\d{2}-\d{2})/)?.[1] || '';
        if (rawEnd && dateOnly) {
            const endDt = new Date(`${dateOnly}T${rawEnd.length === 5 ? rawEnd + ':00' : rawEnd}`);
            if (!Number.isNaN(endDt.getTime()) && endDt.getTime() > startMs) {
                endMs = endDt.getTime();
            }
        }
        if (now >= startMs && now < endMs) {
            return { label: 'Ongoing', cls: 'is-ongoing', isPast: false };
        }
        if (now >= endMs) {
            return { label: 'Completed', cls: 'is-past', isPast: true };
        }
    }
    return { label: 'Upcoming', cls: 'is-upcoming', isPast: false };
}

function formatAlumniEventTimeRange(event) {
    const startRaw = String(event?.time || event?.start_time || '').trim();
    const endRaw = String(event?.time_end || event?.end_time || event?.endTime || '').trim();
    const fmtTime = (t) => {
        if (!t) return '';
        const m = t.match(/^(\d{1,2}):(\d{2})/);
        if (!m) return t;
        let h = parseInt(m[1], 10);
        const min = m[2];
        const ampm = h >= 12 ? 'PM' : 'AM';
        h = h % 12 || 12;
        return `${h}:${min} ${ampm}`;
    };
    const startStr = fmtTime(startRaw);
    const endStr = fmtTime(endRaw);
    if (startStr && endStr) return `${startStr} to ${endStr}`;
    return startStr || '';
}

function formatAlumniEventLongDate(event) {
    const { dateKey, validDate } = getAlumniEventDateParts(event);
    if (dateKey) {
        const d = new Date(`${dateKey}T00:00:00`);
        if (!Number.isNaN(d.getTime())) {
            return d.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
        }
    }
    if (validDate) {
        return validDate.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
    }
    return '';
}

function formatAlumniEventPostedHtml(event) {
    const ts = event?.published_at || event?.created_at || '';
    if (!ts) return '';
    if (window.TimeAgo && typeof window.TimeAgo.render === 'function') {
        return window.TimeAgo.render(ts, { prefix: 'Posted ', className: 'time-ago-text' });
    }
    return `<span class="time-ago-text">Posted ${escapeHtml(formatDateTime(ts))}</span>`;
}

function ensureAlumniEventDetailsModal() {
    let backdrop = document.getElementById('alumniEventDetailsBackdrop');
    if (backdrop) return backdrop;

    backdrop = document.createElement('div');
    backdrop.id = 'alumniEventDetailsBackdrop';
    backdrop.className = 'alumni-event-modal-backdrop';
    backdrop.setAttribute('role', 'dialog');
    backdrop.setAttribute('aria-modal', 'true');
    backdrop.setAttribute('aria-labelledby', 'alumniEventModalTitle');
    backdrop.innerHTML = `
        <div class="alumni-event-modal">
            <div class="alumni-event-modal-head">
                <div class="alumni-event-modal-badges" id="alumniEventModalBadges"></div>
                <button type="button" class="alumni-event-modal-close" id="alumniEventModalCloseBtn" aria-label="Close event details">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="alumni-event-modal-body" id="alumniEventModalBody"></div>
            <div class="alumni-event-modal-foot">
                <button type="button" class="alumni-event-modal-btn" id="alumniEventModalDoneBtn">Close</button>
            </div>
        </div>
    `;

    const close = () => {
        backdrop.classList.remove('open');
        document.body.style.overflow = '';
    };
    backdrop.addEventListener('click', (e) => {
        if (e.target === backdrop) close();
    });
    backdrop.querySelector('#alumniEventModalCloseBtn')?.addEventListener('click', close);
    backdrop.querySelector('#alumniEventModalDoneBtn')?.addEventListener('click', close);
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && backdrop.classList.contains('open')) close();
    });

    document.body.appendChild(backdrop);
    return backdrop;
}

window.openAlumniEventDetailsModal = function (eventId) {
    const list = Array.isArray(window.__alumniEventsList) ? window.__alumniEventsList : [];
    const event = list.find((item) => String(item.id) === String(eventId));
    if (!event) return;

    const backdrop = ensureAlumniEventDetailsModal();
    const badgesEl = backdrop.querySelector('#alumniEventModalBadges');
    const bodyEl = backdrop.querySelector('#alumniEventModalBody');
    const statusMeta = getAlumniEventStatusMeta(event);

    const coverUrl = String(event.image || event.cover_image || event.image_url || '').trim();
    const title = String(event.name || event.title || 'Untitled Event').trim();
    const description = String(event.short_description || event.description || event.details || '').trim();
    const dateStr = formatAlumniEventLongDate(event);
    const timeStr = formatAlumniEventTimeRange(event);
    const location = String(event.location || event.venue || '').trim();
    const posterName = String(event.posted_by_name || event.organizer || event.host || 'USTP Alumni Office').trim() || 'USTP Alumni Office';
    const posterRole = String(event.posted_by_role || '').trim();
    const organizer = posterRole ? `${posterName} · ${posterRole}` : posterName;
    const registration = String(event.registration_info || event.registration || event.registration_link || '').trim();
    const postedHtml = formatAlumniEventPostedHtml(event);

    const dkMatch = String(event.date || event.Date || '').match(/^(\d{4})-(\d{2})-(\d{2})/);
    let monLabel = 'EVT';
    let dayLabel = '--';
    if (dkMatch) {
        const dtObj = new Date(Number(dkMatch[1]), Number(dkMatch[2]) - 1, Number(dkMatch[3]));
        if (!Number.isNaN(dtObj.getTime())) {
            monLabel = dtObj.toLocaleDateString('en-US', { month: 'short' }).toUpperCase();
            dayLabel = String(Number(dkMatch[3])).padStart(2, '0');
        }
    }

    if (badgesEl) {
        badgesEl.innerHTML = `
            <span class="alumni-event-type-tag"><i class="fas fa-calendar-alt"></i> EVENT</span>
            <span class="alumni-event-status-tag ${statusMeta.cls}">${escapeHtml(statusMeta.label)}</span>
        `;
    }

    const metaRows = [];
    if (dateStr) {
        metaRows.push(`<p class="aem-meta-line"><i class="fas fa-calendar-day" aria-hidden="true"></i><span class="aem-meta-k">Date:</span><strong>${escapeHtml(dateStr)}</strong></p>`);
    }
    if (timeStr) {
        metaRows.push(`<p class="aem-meta-line"><i class="fas fa-clock" aria-hidden="true"></i><span class="aem-meta-k">Time:</span><strong>${escapeHtml(timeStr)}</strong></p>`);
    }
    if (location) {
        metaRows.push(`<p class="aem-meta-line"><i class="fas fa-location-dot" aria-hidden="true"></i><span class="aem-meta-k">Venue:</span><strong>${escapeHtml(location)}</strong></p>`);
    }
    if (organizer) {
        metaRows.push(`<p class="aem-meta-line"><i class="fas fa-user-tie" aria-hidden="true"></i><span class="aem-meta-k">Posted By:</span><strong>${escapeHtml(organizer)}</strong></p>`);
    }
    const audienceParts = [event.campus_name, event.college_name, event.department_name].map((s) => String(s || '').trim()).filter(Boolean);
    if (audienceParts.length > 0) {
        metaRows.push(`<p class="aem-meta-line"><i class="fas fa-users" aria-hidden="true"></i><span class="aem-meta-k">Audience:</span><strong>${escapeHtml(audienceParts.join(' · '))}</strong></p>`);
    }
    if (registration) {
        metaRows.push(`<p class="aem-meta-line"><i class="fas fa-ticket" aria-hidden="true"></i><span class="aem-meta-k">Registration:</span><strong>${escapeHtml(registration)}</strong></p>`);
    }

    if (bodyEl) {
        bodyEl.innerHTML = `
            <div class="aem-hero-card">
                <div class="aem-date-badge">
                    <span class="aem-date-mon">${escapeHtml(monLabel)}</span>
                    <strong class="aem-date-day">${escapeHtml(dayLabel)}</strong>
                </div>
                <div class="aem-hero-copy">
                    <h3 id="alumniEventModalTitle" class="aem-title">${escapeHtml(title)}</h3>
                    ${postedHtml ? `<div class="aem-posted"><i class="fas fa-clock"></i> ${postedHtml}</div>` : `<div class="aem-posted"><i class="fas fa-user-tie"></i> Posted by ${escapeHtml(organizer)}</div>`}
                </div>
            </div>
            ${coverUrl ? `<div class="aem-cover"><img src="${escapeHtml(coverUrl)}" alt="${escapeHtml(title)}"></div>` : ''}
            ${metaRows.length ? `<div class="aem-meta-grid">${metaRows.join('')}</div>` : ''}
            ${description ? `<div class="aem-desc"><h4><i class="fas fa-align-left" aria-hidden="true"></i> About This Event</h4><p>${escapeHtml(description)}</p></div>` : ''}
        `;
    }

    backdrop.classList.add('open');
    document.body.style.overflow = 'hidden';
    if (window.TimeAgo && typeof window.TimeAgo.refreshAll === 'function') {
        window.TimeAgo.refreshAll(backdrop);
    }
};

/* ---------- Interactive Monthly Events Calendar (Events.html) ---------- */

const alumniCalendarState = {
    year: new Date().getFullYear(),
    month: new Date().getMonth(),
    filter: 'all', // 'all' | 'upcoming' | 'past'
    selectedDateKey: null,
    events: [],
    initialized: false,
};

function initAlumniEventsCalendar(events) {
    alumniCalendarState.events = Array.isArray(events) ? events : [];
    const now = new Date();
    alumniCalendarState.year = now.getFullYear();
    alumniCalendarState.month = now.getMonth();
    alumniCalendarState.selectedDateKey = null;

    if (!alumniCalendarState.initialized) {
        alumniCalendarState.initialized = true;

        document.getElementById('alumniCalPrevBtn')?.addEventListener('click', () => {
            alumniCalendarState.month -= 1;
            if (alumniCalendarState.month < 0) {
                alumniCalendarState.month = 11;
                alumniCalendarState.year -= 1;
            }
            alumniCalendarState.selectedDateKey = null;
            renderAlumniCalendar();
        });

        document.getElementById('alumniCalNextBtn')?.addEventListener('click', () => {
            alumniCalendarState.month += 1;
            if (alumniCalendarState.month > 11) {
                alumniCalendarState.month = 0;
                alumniCalendarState.year += 1;
            }
            alumniCalendarState.selectedDateKey = null;
            renderAlumniCalendar();
        });

        document.getElementById('alumniCalTodayBtn')?.addEventListener('click', () => {
            const today = new Date();
            alumniCalendarState.year = today.getFullYear();
            alumniCalendarState.month = today.getMonth();
            alumniCalendarState.selectedDateKey = null;
            renderAlumniCalendar();
        });

        document.getElementById('alumniCalAgendaResetBtn')?.addEventListener('click', () => {
            alumniCalendarState.selectedDateKey = null;
            renderAlumniCalendar();
        });

        document.querySelectorAll('#alumniCalFilterGroup [data-cal-filter]').forEach((btn) => {
            btn.addEventListener('click', () => {
                alumniCalendarState.filter = btn.dataset.calFilter || 'all';
                document.querySelectorAll('#alumniCalFilterGroup [data-cal-filter]').forEach((b) => {
                    b.classList.toggle('active', b === btn);
                });
                alumniCalendarState.selectedDateKey = null;
                renderAlumniCalendar();
            });
        });
    }

    renderAlumniCalendar();
}

function getFilteredCalendarEvents() {
    const filter = alumniCalendarState.filter;
    return alumniCalendarState.events.filter((ev) => {
        const meta = getAlumniEventStatusMeta(ev);
        if (filter === 'upcoming') return !meta.isPast;
        if (filter === 'past') return meta.isPast;
        return true;
    });
}

function renderAlumniCalendar() {
    const grid = document.getElementById('alumniCalendarGrid');
    const monthLabel = document.getElementById('alumniCalMonthLabel');
    const monthCount = document.getElementById('alumniCalMonthCount');
    if (!grid) return;

    const { year, month } = alumniCalendarState;
    const firstOfMonth = new Date(year, month, 1);
    const daysInMonth = new Date(year, month + 1, 0).getDate();
    const startWeekday = firstOfMonth.getDay();

    const today = new Date();
    const todayKey = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
    const monthPrefix = `${year}-${String(month + 1).padStart(2, '0')}-`;

    if (monthLabel) {
        monthLabel.textContent = firstOfMonth.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
    }

    const filteredEvents = getFilteredCalendarEvents();
    const eventsByDate = {};
    const monthEvents = [];

    filteredEvents.forEach((ev) => {
        const { dateKey } = getAlumniEventDateParts(ev);
        if (!dateKey) return;
        if (!eventsByDate[dateKey]) eventsByDate[dateKey] = [];
        eventsByDate[dateKey].push(ev);
        if (dateKey.startsWith(monthPrefix)) {
            monthEvents.push(ev);
        }
    });

    if (monthCount) {
        monthCount.textContent = `${monthEvents.length} event${monthEvents.length === 1 ? '' : 's'} this month`;
    }

    const cells = [];
    // Leading blank days from previous month
    for (let i = 0; i < startWeekday; i += 1) {
        cells.push('<div class="alumni-cal-cell is-outside" aria-hidden="true"></div>');
    }

    for (let day = 1; day <= daysInMonth; day += 1) {
        const dateKey = `${year}-${String(month + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
        const dayEvents = eventsByDate[dateKey] || [];
        const isToday = dateKey === todayKey;
        const isSelected = dateKey === alumniCalendarState.selectedDateKey;
        const hasMultiple = dayEvents.length > 1;

        const visiblePills = dayEvents.slice(0, 2).map((ev) => {
            const meta = getAlumniEventStatusMeta(ev);
            return `
                <button type="button" class="alumni-cal-event-pill ${meta.cls}" onclick="event.stopPropagation(); openAlumniEventDetailsModal('${escapeHtml(ev.id)}')" title="${escapeHtml(ev.name || 'Event')}">
                    <span class="alumni-cal-event-dot"></span>
                    <span class="alumni-cal-event-name">${escapeHtml(ev.name || 'Untitled Event')}</span>
                </button>
            `;
        }).join('');

        const moreHtml = dayEvents.length > 2
            ? `<button type="button" class="alumni-cal-more-btn" onclick="event.stopPropagation(); selectAlumniCalendarDay('${dateKey}')">+${dayEvents.length - 2} more</button>`
            : '';

        const mobileDots = dayEvents.length > 0
            ? `<div class="alumni-cal-mobile-dots">${dayEvents.slice(0, 3).map(() => '<span></span>').join('')}${dayEvents.length > 3 ? '<em>+</em>' : ''}</div>`
            : '';

        cells.push(`
            <div class="alumni-cal-cell${isToday ? ' is-today' : ''}${isSelected ? ' is-selected' : ''}${dayEvents.length > 0 ? ' has-events' : ''}" onclick="selectAlumniCalendarDay('${dateKey}')">
                <div class="alumni-cal-cell-head">
                    <span class="alumni-cal-day-num">${day}</span>
                    ${hasMultiple ? `<span class="alumni-cal-multi-badge" title="${dayEvents.length} events on this date">${dayEvents.length}</span>` : ''}
                </div>
                <div class="alumni-cal-cell-events">
                    ${visiblePills}
                    ${moreHtml}
                </div>
                ${mobileDots}
            </div>
        `);
    }

    // Trailing blank cells to complete final week row
    const remainder = (startWeekday + daysInMonth) % 7;
    if (remainder !== 0) {
        for (let i = 0; i < 7 - remainder; i += 1) {
            cells.push('<div class="alumni-cal-cell is-outside" aria-hidden="true"></div>');
        }
    }

    grid.innerHTML = cells.join('');
    renderAlumniCalendarAgenda(eventsByDate, monthEvents);
}

window.selectAlumniCalendarDay = function (dateKey) {
    alumniCalendarState.selectedDateKey = dateKey;
    renderAlumniCalendar();
    document.getElementById('alumniCalAgenda')?.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
};

function renderAlumniCalendarAgenda(eventsByDate, monthEvents) {
    const titleEl = document.getElementById('alumniCalAgendaTitle');
    const resetBtn = document.getElementById('alumniCalAgendaResetBtn');
    const listEl = document.getElementById('alumniCalAgendaList');
    if (!listEl) return;

    const selectedKey = alumniCalendarState.selectedDateKey;
    let items = monthEvents;

    if (selectedKey) {
        const d = new Date(`${selectedKey}T00:00:00`);
        const label = !Number.isNaN(d.getTime())
            ? d.toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' })
            : selectedKey;
        if (titleEl) titleEl.textContent = `Events on ${label}`;
        if (resetBtn) resetBtn.hidden = false;
        items = eventsByDate[selectedKey] || [];
    } else {
        const firstOfMonth = new Date(alumniCalendarState.year, alumniCalendarState.month, 1);
        const mLabel = firstOfMonth.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
        if (titleEl) titleEl.textContent = `Events in ${mLabel}`;
        if (resetBtn) resetBtn.hidden = true;
    }

    if (!items.length) {
        listEl.innerHTML = `
            <div class="alumni-cal-empty">
                <i class="fas fa-calendar-xmark"></i>
                <span>${selectedKey ? 'No events scheduled on this date.' : 'No matching events scheduled for this month.'}</span>
            </div>
        `;
        return;
    }

    listEl.innerHTML = items.map((ev) => {
        const posterName = String(ev.posted_by_name || ev.organizer || ev.host || 'USTP Alumni Office').trim() || 'USTP Alumni Office';
        const posterRole = String(ev.posted_by_role || '').trim();
        const posterLabel = posterRole ? `${posterName} · ${posterRole}` : posterName;

        return `
            <article class="alumni-cal-agenda-item alumni-cal-agenda-item--compact" role="button" tabindex="0"
                     onclick="openAlumniEventDetailsModal('${escapeHtml(ev.id)}')"
                     onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openAlumniEventDetailsModal('${escapeHtml(ev.id)}');}">
                <h5 class="alumni-cal-agenda-title">${escapeHtml(ev.name || 'Untitled Event')}</h5>
                <span class="alumni-cal-agenda-poster"><i class="fas fa-user-tie" aria-hidden="true"></i> ${escapeHtml(posterLabel)}</span>
            </article>
        `;
    }).join('');

    if (window.TimeAgo && typeof window.TimeAgo.refreshAll === 'function') {
        window.TimeAgo.refreshAll(listEl);
    }
}

/* ---------- News Page Event Announcements Section (Main.html) ---------- */

function renderAlumniEventAnnouncements(events, searchQuery = '') {
    const section = document.getElementById('alumniEventAnnouncementsSection');
    const grid = document.getElementById('alumniEventAnnouncementsGrid');
    if (!section || !grid) return;

    const query = String(searchQuery || '').trim().toLowerCase();
    const list = (Array.isArray(events) ? events : []).filter((ev) => {
        if (!query) return true;
        const hay = `${ev.name || ''} ${ev.description || ''} ${ev.location || ''} ${ev.status || ''}`.toLowerCase();
        return hay.includes(query);
    });

    if (list.length === 0) {
        section.hidden = true;
        grid.innerHTML = '';
        return;
    }

    // Prioritize upcoming events first, then most recent
    const sorted = [...list].sort((a, b) => {
        const ma = getAlumniEventStatusMeta(a);
        const mb = getAlumniEventStatusMeta(b);
        if (ma.isPast !== mb.isPast) return ma.isPast ? 1 : -1;
        const da = getAlumniEventDateParts(a).validDate?.getTime() || 0;
        const db = getAlumniEventDateParts(b).validDate?.getTime() || 0;
        return ma.isPast ? (db - da) : (da - db);
    });

    section.hidden = false;
    grid.innerHTML = sorted.slice(0, 6).map((ev) => {
        const meta = getAlumniEventStatusMeta(ev);
        const coverUrl = String(ev.image || ev.cover_image || ev.image_url || '').trim();
        const title = String(ev.name || 'Untitled Event').trim();
        const desc = String(ev.description || ev.details || '').trim();
        const shortDesc = desc.length > 130 ? desc.slice(0, 127) + '...' : desc;
        const dateStr = formatAlumniEventLongDate(ev);
        const timeStr = formatAlumniEventTimeRange(ev);
        const location = String(ev.location || ev.venue || '').trim();
        const postedHtml = formatAlumniEventPostedHtml(ev);

        return `
            <article class="event-announcement-card">
                ${coverUrl ? `<div class="event-announcement-cover"><img src="${escapeHtml(coverUrl)}" alt="${escapeHtml(title)}"></div>` : ''}
                <div class="event-announcement-body">
                    <div class="event-announcement-badges">
                        <span class="alumni-event-type-tag"><i class="fas fa-calendar-alt"></i> EVENT</span>
                        <span class="alumni-event-status-tag ${meta.cls}">${escapeHtml(meta.label)}</span>
                    </div>
                    <h4 class="event-announcement-title">${escapeHtml(title)}</h4>
                    ${shortDesc ? `<p class="event-announcement-desc">${escapeHtml(shortDesc)}</p>` : ''}
                    <div class="event-announcement-meta">
                        ${dateStr ? `<div><i class="fas fa-calendar-day"></i><span>${escapeHtml(dateStr)}${timeStr ? ' · ' + escapeHtml(timeStr) : ''}</span></div>` : ''}
                        ${location ? `<div><i class="fas fa-location-dot"></i><span>${escapeHtml(location)}</span></div>` : ''}
                        ${postedHtml ? `<div><i class="fas fa-clock"></i>${postedHtml}</div>` : ''}
                    </div>
                    <div class="event-announcement-foot">
                        <button type="button" class="event-announcement-btn" data-alumni-action="open-event" data-event-id="${Number(ev.id || 0)}">
                            <span>View Event Details</span>
                            <i class="fas fa-arrow-right"></i>
                        </button>
                    </div>
                </div>
            </article>
        `;
    }).join('');

    if (window.TimeAgo && typeof window.TimeAgo.refreshAll === 'function') {
        window.TimeAgo.refreshAll(grid);
    }
}

document.addEventListener('click', (event) => {
    const el = event.target.closest('[data-alumni-action]');
    if (!el) return;
    const action = el.getAttribute('data-alumni-action');
    if (action === 'open-feed-lightbox') {
        const src = el.getAttribute('data-lightbox-src') || '';
        const title = el.getAttribute('data-lightbox-title') || '';
        if (src && typeof window.openFeedLightbox === 'function') {
            window.openFeedLightbox(src, title);
        }
    } else if (action === 'open-event') {
        const evId = el.getAttribute('data-event-id') || '';
        if (evId && typeof openAlumniEventDetailsModal === 'function') {
            openAlumniEventDetailsModal(evId);
        }
    }
});
