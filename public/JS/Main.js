const loginBtn = document.getElementById('loginBtn');
const loginAlert = document.getElementById('loginAlert');
const signupAlert = document.getElementById('signupAlert');
const signupProgress = document.getElementById('signupProgress');
const signupSteps = document.getElementById('signupSteps');
const tabButtons = Array.from(document.querySelectorAll('.tab-btn'));
const forms = Array.from(document.querySelectorAll('.form'));
const openSignupLink = document.getElementById('openSignupLink');
const backToLoginLink = document.getElementById('backToLoginLink');
const appBaseUrl = window.appBaseUrl || `${window.location.origin}/`;
const signupOptions = window.signupOptions || {};
const psgcApiUrls = {
  provinces: 'https://psgc.gitlab.io/api/provinces.json',
  municipalities: 'https://psgc.gitlab.io/api/municipalities.json',
  cities: 'https://psgc.gitlab.io/api/cities.json',
  barangays: 'https://psgc.gitlab.io/api/barangays.json',
};
const psgcData = {
  provinces: [],
  municipalities: [],
  cities: [],
  barangays: [],
};
const signupState = {
  firstName: '',
  lastName: '',
  suffix: '',
  customSuffix: '',
  campusId: '',
  campusName: '',
  college: '',
  course: '',
  graduationYear: '',
  provinceCode: '',
  municipalityCode: '',
  barangayCode: '',
  province: '',
  municipality: '',
  barangay: '',
  contactNumber: '',
  sex: '',
  email: '',
  password: '',
  confirmPassword: '',
  isEmailVerified: false,
  otpSent: false,
  otpCooldownSeconds: 0,
  otpCode: '',
  mailSent: false,
  privacyConsent: false,
};
let signupStep = 1;
let countdownTimer = null;
let otpCooldownTimer = null;
let otpCooldownUntilMs = 0;
let loginRateLimitTimer = null;
let loginRateLimitRemaining = 0;
let loginLockUntilMs = 0;
let signupRateLimitTimer = null;
let signupRateLimitRemaining = 0;
let signupLockUntilMs = 0;
let signupLockPrefixMsg = 'Too many registration attempts.';
let psgcLoaded = false;
let psgcLoading = false;

const STORAGE_KEYS = {
  deviceId: 'gradvision_device_id',
  loginLockUntil: 'gradvision_login_lock_until_ms',
  signupLockUntil: 'gradvision_signup_lock_until_ms',
  signupLockMsg: 'gradvision_signup_lock_msg',
  otpCooldownUntil: 'gradvision_otp_cooldown_until_ms',
  activeTab: 'gradvision_active_auth_tab',
};

function getOrCreateClientDeviceId() {
  const cookieMatch = document.cookie.match(/(?:^|;\s*)gv_device_id=([a-zA-Z0-9_-]{16,64})/);
  let deviceId = '';
  try {
    deviceId = localStorage.getItem(STORAGE_KEYS.deviceId) || '';
  } catch (e) {
    deviceId = '';
  }

  if (!/^[a-zA-Z0-9_-]{16,64}$/.test(deviceId) && cookieMatch) {
    deviceId = cookieMatch[1];
  }

  if (!/^[a-zA-Z0-9_-]{16,64}$/.test(deviceId)) {
    const bytes = new Uint8Array(16);
    if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
      window.crypto.getRandomValues(bytes);
    } else {
      for (let i = 0; i < bytes.length; i += 1) {
        bytes[i] = Math.floor(Math.random() * 256);
      }
    }
    deviceId = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  }

  try {
    localStorage.setItem(STORAGE_KEYS.deviceId, deviceId);
  } catch (e) {
    // ignore
  }
  document.cookie = `gv_device_id=${deviceId}; path=/; max-age=31536000; SameSite=Lax`;

  return deviceId;
}

function getClientDeviceFingerprint() {
  const nav = window.navigator || {};
  const scr = window.screen || {};
  const tz = (typeof Intl !== 'undefined' && Intl.DateTimeFormat)
    ? (Intl.DateTimeFormat().resolvedOptions().timeZone || '')
    : '';
  return [
    nav.userAgent || '',
    nav.platform || '',
    `${scr.width || 0}x${scr.height || 0}x${scr.colorDepth || 0}`,
    nav.hardwareConcurrency || '',
    nav.deviceMemory || '',
    tz,
    nav.language || '',
  ].join('|');
}

function getDeviceHeaders() {
  return {
    'X-Device-Id': getOrCreateClientDeviceId(),
    'X-Device-Fingerprint': getClientDeviceFingerprint(),
  };
}

function readStorageInt(key) {
  try {
    const val = Number(localStorage.getItem(key) || 0);
    return Number.isFinite(val) ? val : 0;
  } catch (e) {
    return 0;
  }
}

function writeStorageVal(key, val) {
  try {
    if (val === null || val === undefined || val === 0 || val === '') {
      localStorage.removeItem(key);
    } else {
      localStorage.setItem(key, String(val));
    }
  } catch (e) {
    // Non-blocking if storage is unavailable
  }
}

function resolveTargetUntilMs(storageKey, seconds, explicitUntilMs = null) {
  const now = Date.now();
  if (explicitUntilMs && explicitUntilMs > now) {
    writeStorageVal(storageKey, explicitUntilMs);
    return explicitUntilMs;
  }

  const secs = Math.max(0, Math.ceil(Number(seconds) || 0));
  if (secs <= 0) {
    writeStorageVal(storageKey, 0);
    return 0;
  }

  const candidateMs = now + secs * 1000;
  const savedMs = readStorageInt(storageKey);
  if (savedMs > now && Math.abs(savedMs - candidateMs) <= 2500) {
    return savedMs;
  }

  writeStorageVal(storageKey, candidateMs);
  return candidateMs;
}

function updateLoginLockUi() {
  if (loginBtn) {
    loginBtn.disabled = loginRateLimitRemaining > 0;
    loginBtn.classList.remove('btn-loading');
    loginBtn.removeAttribute('aria-busy');
    if (loginRateLimitRemaining > 0) {
      loginBtn.innerHTML = `<span>Locked (${loginRateLimitRemaining}s)</span>`;
    } else {
      setLoginButtonLoading(false);
    }
  }
  if (loginRateLimitRemaining > 0) {
    showAlert(
      loginAlert,
      `Too many failed login attempts. Please wait ${loginRateLimitRemaining} seconds before trying again.`,
      'error',
      0
    );
  } else if (loginAlert && loginAlert.textContent.includes('Too many failed login attempts')) {
    loginAlert.style.display = 'none';
  }
}

function startLoginRateLimitCooldown(seconds, explicitUntilMs = null) {
  clearInterval(loginRateLimitTimer);
  loginLockUntilMs = resolveTargetUntilMs(STORAGE_KEYS.loginLockUntil, seconds, explicitUntilMs);
  loginRateLimitRemaining = Math.max(0, Math.ceil((loginLockUntilMs - Date.now()) / 1000));
  if (loginRateLimitRemaining <= 0) {
    loginLockUntilMs = 0;
    writeStorageVal(STORAGE_KEYS.loginLockUntil, 0);
    updateLoginLockUi();
    return;
  }

  updateLoginLockUi();
  loginRateLimitTimer = setInterval(() => {
    loginRateLimitRemaining = Math.max(0, Math.ceil((loginLockUntilMs - Date.now()) / 1000));
    if (loginRateLimitRemaining <= 0) {
      loginRateLimitRemaining = 0;
      loginLockUntilMs = 0;
      writeStorageVal(STORAGE_KEYS.loginLockUntil, 0);
      clearInterval(loginRateLimitTimer);
    }
    updateLoginLockUi();
  }, 500);
}

function applySignupLockButtonsUi() {
  const signupBtn = document.getElementById('signupBtn');
  const verifyBtn = document.getElementById('verifyOtpBtn');
  if (signupBtn) {
    signupBtn.disabled = signupRateLimitRemaining > 0;
    if (signupRateLimitRemaining > 0) {
      signupBtn.textContent = `Wait ${signupRateLimitRemaining}s`;
    } else {
      signupBtn.textContent = signupStep === 3 ? 'Create Account' : 'Next';
    }
  }
  if (verifyBtn) {
    verifyBtn.disabled = signupRateLimitRemaining > 0;
    verifyBtn.textContent = signupRateLimitRemaining > 0 ? `Wait ${signupRateLimitRemaining}s` : 'Verify';
  }
}

function updateSignupLockUi() {
  applySignupLockButtonsUi();

  if (signupRateLimitRemaining > 0) {
    showAlert(
      signupAlert,
      `${signupLockPrefixMsg} Please wait ${signupRateLimitRemaining} seconds before trying again.`,
      'error',
      0
    );
  } else if (signupAlert && signupAlert.textContent.includes('Please wait')) {
    hideSignupAlert();
  }
}

function startSignupRateLimitCooldown(seconds, prefixMessage = null, explicitUntilMs = null) {
  clearInterval(signupRateLimitTimer);
  if (prefixMessage) {
    signupLockPrefixMsg = String(prefixMessage)
      .replace(/\s*Please wait \d+ seconds.*$/i, '')
      .trim() || 'Too many registration attempts.';
    writeStorageVal(STORAGE_KEYS.signupLockMsg, signupLockPrefixMsg);
  } else {
    try {
      const savedMsg = localStorage.getItem(STORAGE_KEYS.signupLockMsg);
      if (savedMsg) signupLockPrefixMsg = savedMsg;
    } catch (e) {
      // ignore
    }
  }

  signupLockUntilMs = resolveTargetUntilMs(STORAGE_KEYS.signupLockUntil, seconds, explicitUntilMs);
  signupRateLimitRemaining = Math.max(0, Math.ceil((signupLockUntilMs - Date.now()) / 1000));
  if (signupRateLimitRemaining <= 0) {
    signupLockUntilMs = 0;
    writeStorageVal(STORAGE_KEYS.signupLockUntil, 0);
    writeStorageVal(STORAGE_KEYS.signupLockMsg, '');
    updateSignupLockUi();
    return;
  }

  updateSignupLockUi();
  signupRateLimitTimer = setInterval(() => {
    signupRateLimitRemaining = Math.max(0, Math.ceil((signupLockUntilMs - Date.now()) / 1000));
    if (signupRateLimitRemaining <= 0) {
      signupRateLimitRemaining = 0;
      signupLockUntilMs = 0;
      writeStorageVal(STORAGE_KEYS.signupLockUntil, 0);
      writeStorageVal(STORAGE_KEYS.signupLockMsg, '');
      clearInterval(signupRateLimitTimer);
    }
    updateSignupLockUi();
  }, 500);
}

function appUrl(path) {
  return new URL(path.replace(/^\/+/, ''), appBaseUrl).toString();
}

function postForm(url, payload) {
  const formData = new FormData();

  Object.entries(payload).forEach(([key, value]) => {
    formData.append(key, value);
  });

  return fetch(appUrl(url), {
    method: 'POST',
    headers: getDeviceHeaders(),
    body: formData,
    credentials: 'same-origin',
  });
}

function showAlert(element, message, type, duration = 3000) {
  if (!element) return;

  element.textContent = message;
  element.className = `alert ${type}`;
  element.style.display = 'block';

  if (duration > 0) {
    setTimeout(() => {
      element.style.display = 'none';
    }, duration);
  }
}

function hideSignupAlert() {
  if (!signupAlert) return;
  signupAlert.textContent = '';
  signupAlert.className = 'alert';
  signupAlert.style.display = 'none';
}

function switchTab(targetId) {
  writeStorageVal(STORAGE_KEYS.activeTab, targetId);
  tabButtons.forEach((button) => {
    button.classList.toggle('active', button.dataset.target === targetId);
  });

  forms.forEach((form) => {
    form.classList.toggle('active', form.id === targetId);
  });
}

function escapeHtml(value) {
  return String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

function renderOptions(items, selectedValue, placeholder) {
  const options = [`<option value="">${escapeHtml(placeholder)}</option>`];

  items.forEach((item) => {
    const selected = item === selectedValue ? ' selected' : '';
    options.push(`<option value="${escapeHtml(item)}"${selected}>${escapeHtml(item)}</option>`);
  });

  return options.join('');
}

function renderObjectOptions(items, selectedValue, placeholder) {
  const options = [`<option value="">${escapeHtml(placeholder)}</option>`];

  items.forEach((item) => {
    const selected = item.value === selectedValue ? ' selected' : '';
    options.push(`<option value="${escapeHtml(item.value)}"${selected}>${escapeHtml(item.label)}</option>`);
  });

  return options.join('');
}

function getCampuses() {
  const list = Array.isArray(signupOptions?.campuses) ? signupOptions.campuses : [];
  return list.map((c) => ({
    value: String(c.id),
    label: String(c.name || ''),
  }));
}

function getCampusNameById(campusId) {
  const found = (Array.isArray(signupOptions?.campuses) ? signupOptions.campuses : [])
    .find((c) => String(c.id) === String(campusId));
  return found ? String(found.name || '') : '';
}

function getColleges(campusId) {
  if (!campusId) return [];
  const byCampus = signupOptions?.byCampus || {};
  const map = byCampus[String(campusId)];
  return map && typeof map === 'object' ? Object.keys(map) : [];
}

function getCourses(campusId, college) {
  if (!campusId || !college) return [];
  const byCampus = signupOptions?.byCampus || {};
  const map = byCampus[String(campusId)];
  return map && Array.isArray(map[college]) ? map[college] : [];
}

function sortByName(items) {
  return [...items].sort((first, second) => String(first.name || '').localeCompare(String(second.name || '')));
}

function toAddressOption(item) {
  return {
    value: item.code,
    label: item.name,
  };
}

function getProvinces() {
  return sortByName(psgcData.provinces).map(toAddressOption);
}

function getLocalities() {
  if (!signupState.provinceCode) return [];

  const localities = [...psgcData.municipalities, ...psgcData.cities]
    .filter((locality) => locality.provinceCode === signupState.provinceCode);

  return sortByName(localities).map(toAddressOption);
}

function getBarangays() {
  if (!signupState.municipalityCode) return [];

  return sortByName(psgcData.barangays)
    .filter((barangay) => {
      const localityCode = barangay.cityCode || barangay.municipalityCode;
      return localityCode === signupState.municipalityCode;
    })
    .map(toAddressOption);
}

function findAddressName(collectionName, code) {
  return psgcData[collectionName].find((item) => item.code === code)?.name || '';
}

function syncAddressNames() {
  signupState.province = findAddressName('provinces', signupState.provinceCode);
  signupState.municipality = findAddressName('municipalities', signupState.municipalityCode)
    || findAddressName('cities', signupState.municipalityCode);
  signupState.barangay = findAddressName('barangays', signupState.barangayCode);
}

async function fetchPsgcCollection(key) {
  const response = await fetch(psgcApiUrls[key], { cache: 'force-cache' });

  if (!response.ok) {
    throw new Error(`Unable to load ${key}.`);
  }

  return response.json();
}

const psgcBarangayCache = new Map();

async function loadBarangaysForLocality(municipalityCode) {
  const code = String(municipalityCode || '').trim();
  if (!code) {
    psgcData.barangays = [];
    return;
  }
  if (psgcBarangayCache.has(code)) {
    psgcData.barangays = psgcBarangayCache.get(code);
    return;
  }
  try {
    const response = await fetch(`https://psgc.gitlab.io/api/cities-municipalities/${encodeURIComponent(code)}/barangays.json`, { cache: 'force-cache' });
    if (!response.ok) throw new Error('Unable to load barangays.');
    const list = await response.json();
    const safeList = Array.isArray(list) ? list : [];
    psgcBarangayCache.set(code, safeList);
    psgcData.barangays = safeList;
  } catch (error) {
    psgcData.barangays = [];
    showAlert(signupAlert, 'Unable to load barangays for the selected city/municipality. Please retry.', 'error', 4000);
  }
}

async function loadPsgcAddressData() {
  if (psgcLoaded || psgcLoading) return;

  psgcLoading = true;
  try {
    // Load only provinces, municipalities, and cities upfront (~150 KB).
    // Barangays (~42,000 rows) are lazy-loaded per selected locality!
    const [provinces, municipalities, cities] = await Promise.all([
      fetchPsgcCollection('provinces'),
      fetchPsgcCollection('municipalities'),
      fetchPsgcCollection('cities'),
    ]);

    psgcData.provinces = provinces;
    psgcData.municipalities = municipalities;
    psgcData.cities = cities;
    psgcData.barangays = [];
    psgcLoaded = true;
    if (signupState.municipalityCode) {
      await loadBarangaysForLocality(signupState.municipalityCode);
    }
    syncAddressNames();
    renderStep();
  } catch (error) {
    showAlert(signupAlert, 'Unable to load address options. Please refresh and try again.', 'error', 0);
  } finally {
    psgcLoading = false;
  }
}

function syncSignupState() {
  Object.keys(signupState).forEach((key) => {
    const field = document.querySelector(`[data-signup-field="${key}"]`);
    if (!field) return;
    if (field.type === 'checkbox') {
      signupState[key] = Boolean(field.checked);
    } else {
      signupState[key] = field.value.trim();
    }
  });
}

function getPasswordRules() {
  return {
    length: signupState.password.length >= 8,
    uppercase: /[A-Z]/.test(signupState.password),
    number: /\d/.test(signupState.password),
    match: signupState.password.length > 0 && signupState.password === signupState.confirmPassword,
  };
}

function renderProgress() {
  if (!signupProgress) return;

  signupProgress.innerHTML = [1, 2, 3, 4].map((step) => {
    const stateClass = step < signupStep ? 'completed' : step === signupStep ? 'active' : '';
    const label = step < signupStep ? '&#10003;' : step;
    return `<div class="progress-step ${stateClass}"><span>${label}</span></div>`;
  }).join('');
}

function renderFieldError(fieldName, errors) {
  return errors[fieldName] ? `<div class="field-error">${escapeHtml(errors[fieldName])}</div>` : '';
}

function invalidClass(fieldName, errors) {
  return errors[fieldName] ? ' is-invalid' : '';
}

function renderPasswordChecklist() {
  const rules = getPasswordRules();
  const items = [
    ['length', 'At least 8 characters'],
    ['uppercase', 'At least 1 uppercase letter'],
    ['number', 'At least 1 number'],
    ['match', 'Passwords match'],
  ];

  return `
    <ul class="password-checklist">
      ${items.map(([key, label]) => `
        <li class="${rules[key] ? 'checked' : ''}">
          <span>${rules[key] ? '&#10003;' : '&#9675;'}</span>${label}
        </li>
      `).join('')}
    </ul>
  `;
}

function renderStep(errors = {}) {
  if (!signupSteps) return;

  renderProgress();

  if (signupStep === 1) {
    signupSteps.innerHTML = `
      <div class="signup-step">
        <div class="form-group">
          <label>First Name</label>
          <input type="text" id="signupFirstName" data-signup-field="firstName" data-case="person" value="${escapeHtml(signupState.firstName)}" placeholder="Enter your first name" autocomplete="given-name" class="${invalidClass('firstName', errors)}">
          ${renderFieldError('firstName', errors)}
        </div>
        <div class="form-group">
          <label>Last Name</label>
          <input type="text" id="signupLastName" data-signup-field="lastName" data-case="upper" value="${escapeHtml(signupState.lastName)}" placeholder="Enter your last name" autocomplete="family-name" class="${invalidClass('lastName', errors)}">
          ${renderFieldError('lastName', errors)}
        </div>
        <div class="form-group">
          <label for="signupSuffix">Suffix <span style="color:#64748b;font-weight:400;font-size:12px;">(Optional)</span></label>
          <select id="signupSuffix" data-signup-field="suffix" autocomplete="honorific-suffix" class="${invalidClass('suffix', errors)}">
            ${['', 'Jr.', 'Sr.', 'II', 'III', 'IV', 'V', 'Other'].map((opt) => {
              const label = opt === '' ? 'None' : opt;
              const sel = signupState.suffix === opt ? ' selected' : '';
              return `<option value="${escapeHtml(opt)}"${sel}>${escapeHtml(label)}</option>`;
            }).join('')}
          </select>
          ${renderFieldError('suffix', errors)}
        </div>
        ${signupState.suffix === 'Other' ? `
          <div class="form-group">
            <label for="signupCustomSuffix">Custom Suffix</label>
            <input type="text" id="signupCustomSuffix" data-signup-field="customSuffix" data-case="suffix" value="${escapeHtml(signupState.customSuffix)}" placeholder="Enter your suffix (e.g. VI, PhD)" maxlength="20" class="${invalidClass('customSuffix', errors)}">
            ${renderFieldError('customSuffix', errors)}
          </div>
        ` : ''}
        <div class="form-group">
          <label>Campus</label>
          <select id="signupCampus" data-signup-field="campusId" class="${invalidClass('campusId', errors)}">
            ${renderObjectOptions(getCampuses(), signupState.campusId, 'Select your campus')}
          </select>
          ${renderFieldError('campusId', errors)}
        </div>
        <div class="form-group">
          <label>College</label>
          <select id="signupCollege" data-signup-field="college" autocomplete="organization" ${getColleges(signupState.campusId).length ? '' : 'disabled'} class="${invalidClass('college', errors)}">
            ${renderOptions(getColleges(signupState.campusId), signupState.college, signupState.campusId ? 'Select your college' : 'Select your campus first')}
          </select>
          ${renderFieldError('college', errors)}
        </div>
        <div class="form-group">
          <label>Course</label>
          <select id="signupCourse" data-signup-field="course" autocomplete="organization-title" ${getCourses(signupState.campusId, signupState.college).length ? '' : 'disabled'} class="${invalidClass('course', errors)}">
            ${renderOptions(getCourses(signupState.campusId, signupState.college), signupState.course, signupState.college ? 'Select your course' : 'Select your college first')}
          </select>
          ${renderFieldError('course', errors)}
        </div>
        <div class="form-group">
          <label>Year Graduated</label>
          <input type="number" id="signupGraduationYear" data-signup-field="graduationYear" value="${escapeHtml(signupState.graduationYear)}" placeholder="Enter your graduation year" min="1900" max="2099" inputmode="numeric" class="${invalidClass('graduationYear', errors)}">
          ${renderFieldError('graduationYear', errors)}
        </div>
        <button class="btn-signup" id="signupBtn" type="button">Next</button>
      </div>
    `;
  }

  if (signupStep === 2) {
    signupSteps.innerHTML = `
      <div class="signup-step">
        <div class="form-group">
          <label>Province</label>
          <select id="signupProvince" data-signup-field="provinceCode" ${psgcLoaded ? '' : 'disabled'} class="${invalidClass('province', errors)}">
            ${renderObjectOptions(getProvinces(), signupState.provinceCode, psgcLoaded ? 'Select your province' : 'Loading address options...')}
          </select>
          ${renderFieldError('province', errors)}
        </div>
        <div class="form-group">
          <label>Municipality / City</label>
          <select id="signupMunicipality" data-signup-field="municipalityCode" ${getLocalities().length ? '' : 'disabled'} class="${invalidClass('municipality', errors)}">
            ${renderObjectOptions(getLocalities(), signupState.municipalityCode, 'Select your municipality or city')}
          </select>
          ${renderFieldError('municipality', errors)}
        </div>
        <div class="form-group">
          <label>Barangay</label>
          <select id="signupBarangay" data-signup-field="barangayCode" ${getBarangays().length ? '' : 'disabled'} class="${invalidClass('barangay', errors)}">
            ${renderObjectOptions(getBarangays(), signupState.barangayCode, 'Select your barangay')}
          </select>
          ${renderFieldError('barangay', errors)}
        </div>
        <div class="form-group">
          <label>Contact Number</label>
          <input type="text" id="signupContactNumber" data-signup-field="contactNumber" value="${escapeHtml(signupState.contactNumber)}" placeholder="09XXXXXXXXX" maxlength="11" inputmode="numeric" class="${invalidClass('contactNumber', errors)}">
          ${renderFieldError('contactNumber', errors)}
        </div>
        <div class="wizard-actions">
          <button class="btn-back" id="signupBackBtn" type="button">Back</button>
          <button class="btn-signup" id="signupBtn" type="button">Next</button>
        </div>
      </div>
    `;
  }

  if (signupStep === 3) {
    const isVerified = signupState.isEmailVerified;
    const isOtpSent = signupState.otpSent;
    const cooldown = signupState.otpCooldownSeconds;

    signupSteps.innerHTML = `
      <div class="signup-step">
        <div class="form-group">
          <div class="email-label-row">
            <label for="signupEmail">Email Address</label>
            ${isVerified ? `
              <span class="email-verified-badge">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor"><polyline points="20 6 9 17 4 12"/></svg>
                Email Verified
              </span>
            ` : ''}
          </div>
          <div class="email-input-row">
            <input type="email" id="signupEmail" data-signup-field="email" value="${escapeHtml(signupState.email)}" placeholder="Enter your email address (e.g. name@ustp.edu.ph)" autocomplete="email" class="${invalidClass('email', errors)}" ${isVerified ? 'readonly style="background:#f8fafc; color:#1e293b; font-weight:600;"' : ''}>
            ${isVerified ? `
              <button type="button" class="btn-edit-email" id="editEmailBtn" title="Use a different email">Change</button>
            ` : `
              <button type="button" class="btn-send-otp" id="sendOtpBtn" ${cooldown > 0 ? 'disabled' : ''}>
                ${cooldown > 0 ? `Resend in ${cooldown}s` : (isOtpSent ? 'Resend Code' : 'Send Code')}
              </button>
            `}
          </div>
          ${renderFieldError('email', errors)}

          ${!isVerified && isOtpSent ? `
            <div class="otp-box">
              <div class="otp-box-header">
                <div class="otp-box-icon">
                  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                </div>
                <div class="otp-box-text">
                  <h4>Verification Code Sent to Email</h4>
                  <p>A 6-digit code has been delivered to <strong>${escapeHtml(signupState.email)}</strong>. Please check your inbox (and spam folder).</p>
                </div>
              </div>

              <div class="otp-input-row">
                <input type="text" id="signupOtpCode" class="otp-input" maxlength="6" value="${escapeHtml(signupState.otpCode)}" placeholder="••••••" inputmode="numeric" autocomplete="one-time-code">
                <button type="button" class="btn-verify-otp" id="verifyOtpBtn">Verify</button>
              </div>

              <div class="otp-footer">
                <span>Didn't receive code?</span>
                ${cooldown > 0 ? `
                  <span style="color:#64748b;">Resend in <strong>${cooldown}s</strong></span>
                ` : `
                  <button type="button" class="btn-resend-link" id="resendOtpLink">Resend Code</button>
                `}
              </div>
            </div>
          ` : ''}
        </div>

        <div class="form-group">
          <label for="signupPassword">Password</label>
          <div class="password-input-wrap">
            <input type="password" id="signupPassword" data-signup-field="password" value="${escapeHtml(signupState.password)}" placeholder="Create a password" autocomplete="new-password" class="${invalidClass('password', errors)}">
            <button type="button" class="password-toggle-btn" data-toggle-password="signupPassword" aria-label="Show password" aria-pressed="false" title="Show password">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                <circle cx="12" cy="12" r="3"/>
              </svg>
            </button>
          </div>
          ${renderFieldError('password', errors)}
        </div>
        <div class="form-group">
          <label for="signupConfirmPassword">Confirm Password</label>
          <div class="password-input-wrap">
            <input type="password" id="signupConfirmPassword" data-signup-field="confirmPassword" value="${escapeHtml(signupState.confirmPassword)}" placeholder="Confirm your password" autocomplete="new-password" class="${invalidClass('confirmPassword', errors)}">
            <button type="button" class="password-toggle-btn" data-toggle-password="signupConfirmPassword" aria-label="Show confirm password" aria-pressed="false" title="Show password">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                <circle cx="12" cy="12" r="3"/>
              </svg>
            </button>
          </div>
          ${renderFieldError('confirmPassword', errors)}
          ${renderPasswordChecklist()}
        </div>
        <div class="form-group">
          <label for="signupSex">Sex <span style="color:#64748b;font-weight:400;">(Optional — for demographic analytics)</span></label>
          <select id="signupSex" data-signup-field="sex" class="${invalidClass('sex', errors)}">
            <option value="" ${signupState.sex === '' ? 'selected' : ''}>Prefer not to say / Skip</option>
            <option value="Male" ${signupState.sex === 'Male' ? 'selected' : ''}>Male</option>
            <option value="Female" ${signupState.sex === 'Female' ? 'selected' : ''}>Female</option>
          </select>
          ${renderFieldError('sex', errors)}
        </div>
        <div class="form-group">
          <div class="privacy-consent-box" style="background:#f8fafc;border:1px solid ${errors.privacyConsent ? '#dc2626' : '#cbd5e1'};border-radius:10px;padding:12px 14px;font-size:12.5px;line-height:1.5;color:#334155;">
            <div style="font-weight:700;color:#0f172a;margin-bottom:6px;">
              Data Privacy Notice &amp; Informed Consent (RA 10173)
            </div>
            <p style="margin:0 0 8px 0;">
              In compliance with the <strong>Data Privacy Act of 2012 (Republic Act No. 10173)</strong>, USTP collects and processes your registration, contact, academic, and alumni tracer survey data solely for official graduate employability tracking, accreditation reporting, and university alumni services. Records and uploaded files are stored in encrypted cloud infrastructure (Supabase). If you later choose to request a Digital Alumni ID and upload a portrait photo, the image may be checked via Google Gemini Vision AI strictly for ID portrait quality validation.
            </p>
            <label for="signupPrivacyConsent" style="display:flex;align-items:flex-start;gap:9px;cursor:pointer;margin:0;color:#0f172a;font-weight:500;">
              <input type="checkbox" id="signupPrivacyConsent" data-signup-field="privacyConsent" ${signupState.privacyConsent ? 'checked' : ''} style="margin-top:3px;width:16px;height:16px;accent-color:#1b365d;flex-shrink:0;cursor:pointer;">
              <span>I have read and understood the Data Privacy Notice above and voluntarily give my informed consent to the collection and processing of my personal data.</span>
            </label>
          </div>
          ${renderFieldError('privacyConsent', errors)}
        </div>
        <div class="wizard-actions">
          <button class="btn-back" id="signupBackBtn" type="button">Back</button>
          <button class="btn-signup" id="signupBtn" type="button">Create Account</button>
        </div>
      </div>
    `;
  }

  if (signupStep === 4) {
    const resolvedSuffix = signupState.suffix === 'Other' ? signupState.customSuffix.trim() : signupState.suffix.trim();
    const displayFullName = [signupState.firstName, signupState.lastName, resolvedSuffix].filter(Boolean).join(' ').trim();
    signupSteps.innerHTML = `
      <div class="signup-step signup-confirmation">
        <h2>Account created successfully!</h2>
        <p>Welcome, ${escapeHtml(displayFullName)}.</p>
        <p id="signupCountdown">You will be redirected to the login page in 5 seconds...</p>
      </div>
    `;
  }

  attachSignupStepEvents();
  if (signupRateLimitRemaining > 0) {
    applySignupLockButtonsUi();
  }
}

function validateStep(step) {
  const errors = {};

  if (step === 1) {
    const year = Number(signupState.graduationYear);
    if (!signupState.firstName) errors.firstName = 'First name is required.';
    if (!signupState.lastName) errors.lastName = 'Last name is required.';
    if (signupState.suffix === 'Other') {
      const customVal = (signupState.customSuffix || '').trim();
      if (!customVal) {
        errors.customSuffix = 'Please enter your custom suffix or select None.';
      } else if (customVal.length > 20) {
        errors.customSuffix = 'Suffix must be 20 characters or fewer.';
      } else if (!/^[A-Za-z0-9.\-\s]{1,20}$/.test(customVal)) {
        errors.customSuffix = 'Suffix may only contain letters, numbers, periods, hyphens, and spaces.';
      }
    }
    if (!signupState.campusId) errors.campusId = 'Campus is required.';
    if (!signupState.college) errors.college = 'College is required.';
    if (!signupState.course) errors.course = 'Course is required.';
    if (!signupState.graduationYear) {
      errors.graduationYear = 'Year graduated is required.';
    } else if (!Number.isInteger(year) || year < 1900 || year > 2099) {
      errors.graduationYear = 'Enter a year from 1900 to 2099.';
    }
  }

  if (step === 2) {
    syncAddressNames();
    if (!psgcLoaded) errors.province = 'Address options are still loading.';
    if (!signupState.provinceCode) errors.province = 'Province is required.';
    if (!signupState.municipalityCode) errors.municipality = 'Municipality or city is required.';
    if (!signupState.barangayCode) errors.barangay = 'Barangay is required.';
    if (!signupState.contactNumber) {
      errors.contactNumber = 'Contact number is required.';
    } else if (!/^09\d{9}$/.test(signupState.contactNumber)) {
      errors.contactNumber = 'Enter exactly 11 digits starting with 09.';
    }
  }

  if (step === 3) {
    const rules = getPasswordRules();
    if (!signupState.email) {
      errors.email = 'Email address is required.';
    } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(signupState.email.trim())) {
      errors.email = 'Please enter a valid email address.';
    } else if (!signupState.isEmailVerified) {
      errors.email = 'Please verify your email address with the 6-digit code first.';
    }
    if (!signupState.password) {
      errors.password = 'Password is required.';
    } else if (!rules.length || !rules.uppercase || !rules.number) {
      errors.password = 'Password does not meet all requirements.';
    }
    if (!signupState.confirmPassword) {
      errors.confirmPassword = 'Confirm password is required.';
    } else if (!rules.match) {
      errors.confirmPassword = 'Passwords must match.';
    }
    if (!signupState.privacyConsent) {
      errors.privacyConsent = 'Please accept the RA 10173 Data Privacy Notice & Informed Consent to create your account.';
    }
  }

  return errors;
}

function hasErrors(errors) {
  return Object.keys(errors).length > 0;
}

async function checkSignupRecordExists() {
  if (signupRateLimitRemaining > 0) {
    startSignupRateLimitCooldown(signupRateLimitRemaining);
    return false;
  }

  try {
    const response = await postForm('auth/check-signup-record', {
      first_name: signupState.firstName,
      last_name: signupState.lastName,
      campus_id: signupState.campusId,
      campus_name: signupState.campusName || getCampusNameById(signupState.campusId),
      college: signupState.college,
      course: signupState.course,
      graduation_year: signupState.graduationYear,
    });
    const result = await response.json();

    if (response.status === 429 || result.rate_limited) {
      startSignupRateLimitCooldown(result.retry_after || 60, result.message);
      return false;
    }

    if (!response.ok || !result.success) {
      showAlert(signupAlert, result.message || 'No matching alumni record was found.', 'error', 0);
      return false;
    }

    return true;
  } catch (error) {
    showAlert(signupAlert, 'Unable to verify your alumni record right now. Please try again.', 'error', 0);
    return false;
  }
}

async function handleSignup() {
  if (signupRateLimitRemaining > 0) {
    startSignupRateLimitCooldown(signupRateLimitRemaining);
    return;
  }

  syncSignupState();
  hideSignupAlert();

  const errors = validateStep(3);
  if (hasErrors(errors)) {
    renderStep(errors);
    return;
  }

  try {
    const response = await postForm('auth/signup', {
      first_name: signupState.firstName,
      last_name: signupState.lastName,
      suffix: signupState.suffix,
      custom_suffix: signupState.suffix === 'Other' ? signupState.customSuffix : '',
      campus_id: signupState.campusId,
      campus_name: signupState.campusName || getCampusNameById(signupState.campusId),
      college: signupState.college,
      course: signupState.course,
      graduation_year: signupState.graduationYear,
      province: signupState.province,
      municipality: signupState.municipality,
      barangay: signupState.barangay,
      contact_number: signupState.contactNumber,
      sex: signupState.sex,
      email: signupState.email,
      password: signupState.password,
      confirm_password: signupState.confirmPassword,
      privacy_consent: signupState.privacyConsent ? '1' : '0',
    });
    const result = await response.json();

    if (!response.ok || !result.success) {
      if (response.status === 429 || result.rate_limited) {
        startSignupRateLimitCooldown(result.retry_after || 60, result.message);
        return;
      }
      showAlert(signupAlert, result.message || 'Unable to create your account right now.', 'error', 0);
      return;
    }

    showConfirmation();
  } catch (error) {
    showAlert(signupAlert, 'Unable to create your account right now. Please try again.', 'error', 0);
  }
}

async function goToNextSignupStep() {
  syncSignupState();
  hideSignupAlert();

  const errors = validateStep(signupStep);
  if (hasErrors(errors)) {
    renderStep(errors);
    return;
  }

  if (signupStep === 1 && !await checkSignupRecordExists()) {
    return;
  }

  if (signupStep === 3) {
    if (!signupState.isEmailVerified) {
      showAlert(signupAlert, 'Please verify your email address with the 6-digit code first.', 'error');
      renderStep({ email: 'Email verification required.' });
      return;
    }
    handleSignup();
    return;
  }

  signupStep += 1;
  renderStep();
}

function goToPreviousSignupStep() {
  syncSignupState();
  hideSignupAlert();
  signupStep = Math.max(1, signupStep - 1);
  renderStep();
}

function showConfirmation() {
  signupStep = 4;
  renderStep();

  let seconds = 5;
  const countdown = document.getElementById('signupCountdown');
  clearInterval(countdownTimer);

  countdownTimer = setInterval(() => {
    seconds -= 1;

    if (seconds <= 0) {
      clearInterval(countdownTimer);
      document.getElementById('loginIdentifier').value = signupState.email;
      document.getElementById('loginPassword').value = '';
      switchTab('loginForm');
      return;
    }

    if (countdown) {
      countdown.textContent = `You will be redirected to the login page in ${seconds} seconds...`;
    }
  }, 1000);
}

function startOtpCooldown(seconds = 60, explicitUntilMs = null) {
  clearInterval(otpCooldownTimer);
  otpCooldownUntilMs = resolveTargetUntilMs(STORAGE_KEYS.otpCooldownUntil, seconds, explicitUntilMs);
  signupState.otpCooldownSeconds = Math.max(0, Math.ceil((otpCooldownUntilMs - Date.now()) / 1000));

  const updateOtpCooldownUi = () => {
    if (signupStep === 3) {
      const sendBtn = document.getElementById('sendOtpBtn');
      if (sendBtn) {
        if (signupState.otpCooldownSeconds > 0) {
          sendBtn.textContent = `Resend in ${signupState.otpCooldownSeconds}s`;
          sendBtn.disabled = true;
        } else {
          sendBtn.textContent = 'Resend Code';
          sendBtn.disabled = false;
        }
      }

      const resendFooter = document.querySelector('.otp-footer');
      if (resendFooter) {
        resendFooter.innerHTML = `
          <span>Didn't receive code?</span>
          ${signupState.otpCooldownSeconds > 0 ? `
            <span style="color:#64748b;">Resend in <strong>${signupState.otpCooldownSeconds}s</strong></span>
          ` : `
            <button type="button" class="btn-resend-link" id="resendOtpLink">Resend Code</button>
          `}
        `;
        document.getElementById('resendOtpLink')?.addEventListener('click', handleSendOtp);
      }
    }
  };

  updateOtpCooldownUi();
  if (signupState.otpCooldownSeconds <= 0) {
    otpCooldownUntilMs = 0;
    writeStorageVal(STORAGE_KEYS.otpCooldownUntil, 0);
    return;
  }

  otpCooldownTimer = setInterval(() => {
    signupState.otpCooldownSeconds = Math.max(0, Math.ceil((otpCooldownUntilMs - Date.now()) / 1000));
    if (signupState.otpCooldownSeconds <= 0) {
      clearInterval(otpCooldownTimer);
      signupState.otpCooldownSeconds = 0;
      otpCooldownUntilMs = 0;
      writeStorageVal(STORAGE_KEYS.otpCooldownUntil, 0);
    }
    updateOtpCooldownUi();
  }, 500);
}

function restorePersistedRateLimitTimers() {
  const now = Date.now();

  try {
    const savedTab = localStorage.getItem(STORAGE_KEYS.activeTab);
    if (savedTab === 'signupForm' || savedTab === 'loginForm') {
      switchTab(savedTab);
    }
  } catch (e) {
    // ignore
  }

  const savedLoginUntil = readStorageInt(STORAGE_KEYS.loginLockUntil);
  if (savedLoginUntil > now) {
    startLoginRateLimitCooldown(Math.ceil((savedLoginUntil - now) / 1000), savedLoginUntil);
  } else if (savedLoginUntil > 0) {
    writeStorageVal(STORAGE_KEYS.loginLockUntil, 0);
  }

  const savedSignupUntil = readStorageInt(STORAGE_KEYS.signupLockUntil);
  if (savedSignupUntil > now) {
    startSignupRateLimitCooldown(Math.ceil((savedSignupUntil - now) / 1000), null, savedSignupUntil);
  } else if (savedSignupUntil > 0) {
    writeStorageVal(STORAGE_KEYS.signupLockUntil, 0);
    writeStorageVal(STORAGE_KEYS.signupLockMsg, '');
  }

  const savedOtpUntil = readStorageInt(STORAGE_KEYS.otpCooldownUntil);
  if (savedOtpUntil > now) {
    startOtpCooldown(Math.ceil((savedOtpUntil - now) / 1000), savedOtpUntil);
  } else if (savedOtpUntil > 0) {
    writeStorageVal(STORAGE_KEYS.otpCooldownUntil, 0);
  }
}

async function checkServerOtpStatus() {
  try {
    const response = await fetch(appUrl('auth/otp-status'), {
      headers: getDeviceHeaders(),
      credentials: 'same-origin',
    });
    if (!response.ok) return;
    const data = await response.json();

    if (Number(data.login_lockout_remaining) > 0) {
      startLoginRateLimitCooldown(Number(data.login_lockout_remaining));
    }
    if (Number(data.register_lockout_remaining) > 0) {
      startSignupRateLimitCooldown(Number(data.register_lockout_remaining));
    }

    if (data.verified_email) {
      signupState.email = data.verified_email;
      signupState.isEmailVerified = true;
      signupState.otpSent = false;
    } else if (data.has_pending_otp && data.pending_email) {
      signupState.email = data.pending_email;
      signupState.otpSent = true;
      signupState.isEmailVerified = false;
      if (data.cooldown_remaining > 0) {
        startOtpCooldown(data.cooldown_remaining);
      }
    }

    if (signupStep === 3) {
      renderStep();
    }
  } catch (err) {
    // Non-blocking status check
  }
}

async function handleSendOtp() {
  syncSignupState();
  hideSignupAlert();

  const email = signupState.email.trim();
  if (!email) {
    showAlert(signupAlert, 'Please enter your email address first.', 'error');
    document.getElementById('signupEmail')?.focus();
    return;
  }

  if (!/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) {
    showAlert(signupAlert, 'Please enter a valid email address.', 'error');
    document.getElementById('signupEmail')?.focus();
    return;
  }

  const sendBtn = document.getElementById('sendOtpBtn');
  const originalText = sendBtn ? sendBtn.textContent : 'Send Code';
  if (sendBtn) {
    sendBtn.disabled = true;
    sendBtn.textContent = 'Sending...';
  }

  try {
    const response = await postForm('auth/send-otp', { email });
    const result = await response.json();

    if (response.status === 429 || result.rate_limited) {
      const waitSec = result.retry_after || result.cooldown_remaining || 60;
      startOtpCooldown(waitSec);
      showAlert(signupAlert, result.message || `Please wait ${waitSec} seconds before requesting another code.`, 'error', 0);
      return;
    }

    if (!response.ok || !result.success) {
      showAlert(signupAlert, result.message || 'Unable to send verification code.', 'error', 5000);
      if (sendBtn) {
        sendBtn.disabled = false;
        sendBtn.textContent = originalText;
      }
      return;
    }

    signupState.otpSent = true;
    signupState.isEmailVerified = false;
    signupState.mailSent = true;
    startOtpCooldown(result.cooldown || 60);

    showAlert(signupAlert, result.message || `Verification code sent to ${email}`, 'success', 4000);
    renderStep();

    setTimeout(() => {
      document.getElementById('signupOtpCode')?.focus();
    }, 100);
  } catch (err) {
    showAlert(signupAlert, 'Network error sending verification code. Please try again.', 'error', 4000);
    if (sendBtn) {
      sendBtn.disabled = false;
      sendBtn.textContent = originalText;
    }
  }
}

async function handleVerifyOtp() {
  syncSignupState();
  hideSignupAlert();

  const otpInput = document.getElementById('signupOtpCode');
  const otpCode = (otpInput ? otpInput.value : signupState.otpCode).trim();

  if (!otpCode || !/^\d{6}$/.test(otpCode)) {
    showAlert(signupAlert, 'Please enter the valid 6-digit verification code.', 'error');
    otpInput?.focus();
    return;
  }

  const verifyBtn = document.getElementById('verifyOtpBtn');
  if (verifyBtn) {
    verifyBtn.disabled = true;
    verifyBtn.textContent = 'Verifying...';
  }

  try {
    const response = await postForm('auth/verify-otp', {
      email: signupState.email,
      otp: otpCode,
    });
    const result = await response.json();

    if (response.status === 429 || result.rate_limited) {
      startSignupRateLimitCooldown(result.retry_after || 60, result.message);
      return;
    }

    if (!response.ok || !result.success) {
      showAlert(signupAlert, result.message || 'Invalid verification code.', 'error', 4000);
      if (verifyBtn) {
        verifyBtn.disabled = false;
        verifyBtn.textContent = 'Verify';
      }
      return;
    }

    signupState.isEmailVerified = true;
    signupState.otpSent = false;
    signupState.otpCode = '';
    clearInterval(otpCooldownTimer);
    signupState.otpCooldownSeconds = 0;
    otpCooldownUntilMs = 0;
    writeStorageVal(STORAGE_KEYS.otpCooldownUntil, 0);
    writeStorageVal(STORAGE_KEYS.signupLockUntil, 0);

    showAlert(signupAlert, 'Email address verified successfully!', 'success', 3000);
    renderStep();
  } catch (err) {
    showAlert(signupAlert, 'Unable to verify code right now. Please try again.', 'error', 4000);
    if (verifyBtn) {
      verifyBtn.disabled = false;
      verifyBtn.textContent = 'Verify';
    }
  }
}

function handleEditEmail() {
  signupState.isEmailVerified = false;
  signupState.otpSent = false;
  signupState.otpCode = '';
  renderStep();
  setTimeout(() => {
    document.getElementById('signupEmail')?.focus();
  }, 50);
}

function attachSignupStepEvents() {
  document.getElementById('signupBtn')?.addEventListener('click', goToNextSignupStep);
  document.getElementById('signupBackBtn')?.addEventListener('click', goToPreviousSignupStep);
  document.getElementById('sendOtpBtn')?.addEventListener('click', handleSendOtp);
  document.getElementById('verifyOtpBtn')?.addEventListener('click', handleVerifyOtp);
  document.getElementById('editEmailBtn')?.addEventListener('click', handleEditEmail);
  document.getElementById('resendOtpLink')?.addEventListener('click', handleSendOtp);

  const otpInput = document.getElementById('signupOtpCode');
  if (otpInput) {
    otpInput.addEventListener('input', (e) => {
      e.target.value = e.target.value.replace(/\D/g, '').slice(0, 6);
      signupState.otpCode = e.target.value;
    });
    otpInput.addEventListener('keypress', (e) => {
      if (e.key === 'Enter') handleVerifyOtp();
    });
  }

  signupSteps?.querySelectorAll('[data-signup-field]').forEach((field) => {
    field.addEventListener('input', (event) => {
      if (event.target.dataset.signupField === 'contactNumber') {
        event.target.value = event.target.value.replace(/\D/g, '').slice(0, 11);
      }

      syncSignupState();

      if (event.target.dataset.signupField === 'email') {
        if (signupState.isEmailVerified) {
          signupState.isEmailVerified = false;
        }
      }

      if (event.target.dataset.signupField === 'password' || event.target.dataset.signupField === 'confirmPassword') {
        const checklist = document.querySelector('.password-checklist');
        if (checklist) checklist.outerHTML = renderPasswordChecklist();
      }
    });

    field.addEventListener('change', (event) => {
      syncSignupState();

      if (event.target.dataset.signupField === 'suffix') {
        if (signupState.suffix !== 'Other') {
          signupState.customSuffix = '';
        }
        renderStep();
        if (signupState.suffix === 'Other') {
          document.getElementById('signupCustomSuffix')?.focus();
        }
      }

      if (event.target.dataset.signupField === 'campusId') {
        signupState.campusName = getCampusNameById(signupState.campusId);
        signupState.college = '';
        signupState.course = '';
        renderStep();
      }

      if (event.target.dataset.signupField === 'college') {
        signupState.course = '';
        renderStep();
      }

      if (event.target.dataset.signupField === 'provinceCode') {
        signupState.municipalityCode = '';
        signupState.barangayCode = '';
        syncAddressNames();
        renderStep();
      }

      if (event.target.dataset.signupField === 'municipalityCode') {
        signupState.barangayCode = '';
        syncAddressNames();
        loadBarangaysForLocality(signupState.municipalityCode).then(() => {
          syncAddressNames();
          renderStep();
        });
      }

      if (event.target.dataset.signupField === 'barangayCode') {
        syncAddressNames();
      }
    });

    field.addEventListener('keypress', (event) => {
      if (event.key === 'Enter') goToNextSignupStep();
    });
  });

  signupSteps?.querySelectorAll('[data-toggle-password]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const targetId = btn.dataset.togglePassword;
      const input = targetId ? document.getElementById(targetId) : null;
      if (!input) return;

      const showPassword = input.type === 'password';
      input.type = showPassword ? 'text' : 'password';
      btn.setAttribute('aria-pressed', showPassword ? 'true' : 'false');
      const labelBase = targetId === 'signupConfirmPassword' ? 'confirm password' : 'password';
      const nextLabel = showPassword ? `Hide ${labelBase}` : `Show ${labelBase}`;
      btn.setAttribute('aria-label', nextLabel);
      btn.setAttribute('title', showPassword ? 'Hide password' : 'Show password');
      btn.innerHTML = showPassword
        ? '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>'
        : '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    });
  });
}

let isLoggingIn = false;

function setLoginButtonLoading(loading, message = 'Signing In...') {
  if (!loginBtn) return;

  if (loading) {
    loginBtn.disabled = true;
    loginBtn.classList.add('btn-loading');
    loginBtn.setAttribute('aria-busy', 'true');
    loginBtn.innerHTML = `
      <span class="btn-spinner" aria-hidden="true"></span>
      <span>${message}</span>
    `;
  } else {
    loginBtn.disabled = false;
    loginBtn.classList.remove('btn-loading');
    loginBtn.removeAttribute('aria-busy');
    loginBtn.innerHTML = `
      <span>Sign In to Account</span>
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <line x1="5" y1="12" x2="19" y2="12"/>
        <polyline points="12 5 19 12 12 19"/>
      </svg>
    `;
  }
}

async function handleLogin() {
  if (isLoggingIn) return;
  if (loginRateLimitRemaining > 0) {
    startLoginRateLimitCooldown(loginRateLimitRemaining);
    return;
  }

  const identifier = document.getElementById('loginIdentifier').value.trim();
  const password = document.getElementById('loginPassword').value;

  if (!identifier || !password) {
    showAlert(loginAlert, 'Please enter your email and password.', 'error');
    return;
  }

  isLoggingIn = true;
  setLoginButtonLoading(true, 'Signing In...');

  try {
    const response = await postForm('auth/login', { identifier, password });
    const result = await response.json();

    if (response.status === 429 || result.rate_limited) {
      isLoggingIn = false;
      startLoginRateLimitCooldown(result.retry_after || 60);
      return;
    }

    if (!response.ok || !result.success) {
      setLoginButtonLoading(false);
      isLoggingIn = false;
      showAlert(loginAlert, result.message || 'Invalid credentials. Please try again.', 'error', 5000);
      return;
    }

    writeStorageVal(STORAGE_KEYS.loginLockUntil, 0);

    // Mandatory first-login password setup for newly created Head Admin & Coordinator accounts
    if (result.must_change_password === true) {
      setLoginButtonLoading(false);
      isLoggingIn = false;
      const loginPwdInput = document.getElementById('loginPassword');
      if (loginPwdInput) loginPwdInput.value = '';
      openFirstLoginPasswordModal({
        role: result.user?.role || '',
        name: result.user?.name || '',
        email: result.user?.email || '',
        redirect: result.redirect || 'staff/Dashboard.html',
      });
      return;
    }

    // For alumni accounts missing required personal/emergency details, prompt one-time completion before redirect
    if (result.profile_incomplete === true) {
      setLoginButtonLoading(false);
      isLoggingIn = false;
      openAlumniProfileCompletionModal(result.alumni_personal_info || {}, result.redirect || 'alumni/Main.html');
      return;
    }

    setLoginButtonLoading(true, 'Redirecting...');
    showAlert(loginAlert, 'Welcome back! Redirecting to dashboard...', 'success');

    setTimeout(() => {
      window.location.replace(result.redirect || 'staff/Dashboard.html');
    }, 1000);
  } catch (error) {
    setLoginButtonLoading(false);
    isLoggingIn = false;
    showAlert(loginAlert, 'Unable to log in right now. Please try again.', 'error');
  }
}

let pendingProfileCompletionRedirect = 'alumni/Main.html';
const profileCustomSelectMap = new WeakMap();
let profileCustomSelectGlobalsBound = false;

function closeAllProfileCustomSelects(exceptWrapper = null) {
  document.querySelectorAll('.pc-custom-select.is-open').forEach((wrapper) => {
    if (exceptWrapper && wrapper === exceptWrapper) return;
    wrapper.classList.remove('is-open');
    const trigger = wrapper.querySelector('.pc-select-trigger');
    const menu = wrapper._pcMenu || wrapper.querySelector('.pc-select-menu');
    if (trigger) trigger.setAttribute('aria-expanded', 'false');
    if (menu) menu.hidden = true;
  });
}

function positionProfileCustomSelectMenu(trigger, menu) {
  const rect = trigger.getBoundingClientRect();
  const menuHeight = Math.min(224, menu.scrollHeight || 224);
  const spaceBelow = window.innerHeight - rect.bottom - 10;
  const spaceAbove = rect.top - 10;
  const openUpward = spaceBelow < Math.min(180, menuHeight) && spaceAbove > spaceBelow;

  menu.style.width = `${rect.width}px`;
  menu.style.left = `${Math.max(8, Math.min(rect.left, window.innerWidth - rect.width - 8))}px`;

  if (openUpward) {
    const avail = Math.max(120, Math.min(224, spaceAbove - 6));
    menu.style.maxHeight = `${avail}px`;
    menu.style.top = 'auto';
    menu.style.bottom = `${window.innerHeight - rect.top + 6}px`;
  } else {
    const avail = Math.max(120, Math.min(224, spaceBelow - 6));
    menu.style.maxHeight = `${avail}px`;
    menu.style.bottom = 'auto';
    menu.style.top = `${rect.bottom + 6}px`;
  }
}

function refreshProfileCustomSelect(selectEl) {
  if (!selectEl) return;
  const refs = profileCustomSelectMap.get(selectEl);
  if (!refs) return;

  const { wrapper, trigger, valueSpan, menu } = refs;
  const options = Array.from(selectEl.options);
  const selectedOpt = options.find((o) => o.value === selectEl.value) || options[0];

  if (valueSpan) {
    valueSpan.textContent = selectedOpt ? selectedOpt.textContent : '';
    valueSpan.classList.toggle('is-placeholder', !selectEl.value);
  }

  menu.innerHTML = '';
  options.forEach((opt) => {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'pc-select-option';
    if (!opt.value) btn.classList.add('is-placeholder-opt');
    const isSelected = opt.value === selectEl.value;
    if (isSelected) btn.classList.add('is-selected');
    btn.setAttribute('role', 'option');
    btn.setAttribute('aria-selected', isSelected ? 'true' : 'false');
    btn.dataset.value = opt.value;
    btn.innerHTML = `
      <span>${escapeHtml(opt.textContent)}</span>
      <svg class="pc-select-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <polyline points="20 6 9 17 4 12"></polyline>
      </svg>
    `;
    btn.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      const changed = selectEl.value !== opt.value;
      selectEl.value = opt.value;
      refreshProfileCustomSelect(selectEl);
      closeAllProfileCustomSelects();
      trigger.focus();
      if (changed) {
        selectEl.dispatchEvent(new Event('change', { bubbles: true }));
      }
    });
    menu.appendChild(btn);
  });

  if (wrapper.classList.contains('is-open')) {
    positionProfileCustomSelectMenu(trigger, menu);
  }
}

function initProfileCustomSelect(selectEl) {
  if (!selectEl || profileCustomSelectMap.has(selectEl)) return;

  const wrapper = document.createElement('div');
  wrapper.className = 'pc-custom-select';
  selectEl.parentNode.insertBefore(wrapper, selectEl);
  wrapper.appendChild(selectEl);
  selectEl.classList.add('pc-native-select');
  selectEl.tabIndex = -1;

  const trigger = document.createElement('button');
  trigger.type = 'button';
  trigger.className = 'pc-select-trigger';
  trigger.setAttribute('aria-haspopup', 'listbox');
  trigger.setAttribute('aria-expanded', 'false');
  trigger.innerHTML = `
    <span class="pc-select-value is-placeholder"></span>
    <svg class="pc-select-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
      <polyline points="6 9 12 15 18 9"></polyline>
    </svg>
  `;

  const menu = document.createElement('div');
  menu.className = 'pc-select-menu';
  menu.setAttribute('role', 'listbox');
  menu.hidden = true;

  wrapper.appendChild(trigger);
  document.body.appendChild(menu);
  wrapper._pcMenu = menu;

  const valueSpan = trigger.querySelector('.pc-select-value');
  profileCustomSelectMap.set(selectEl, { wrapper, trigger, valueSpan, menu });

  // Clicking the associated <label for="..."> opens/focuses the custom dropdown trigger
  if (selectEl.id) {
    const label = document.querySelector(`label[for="${CSS.escape(selectEl.id)}"]`);
    label?.addEventListener('click', (e) => {
      e.preventDefault();
      trigger.focus();
      trigger.click();
    });
  }

  trigger.addEventListener('click', (e) => {
    e.preventDefault();
    e.stopPropagation();
    const willOpen = !wrapper.classList.contains('is-open');
    closeAllProfileCustomSelects(willOpen ? wrapper : null);
    if (willOpen) {
      refreshProfileCustomSelect(selectEl);
      wrapper.classList.add('is-open');
      trigger.setAttribute('aria-expanded', 'true');
      menu.hidden = false;
      positionProfileCustomSelectMenu(trigger, menu);
      const selectedBtn = menu.querySelector('.pc-select-option.is-selected');
      if (selectedBtn) {
        selectedBtn.scrollIntoView({ block: 'nearest' });
      }
    } else {
      closeAllProfileCustomSelects();
    }
  });

  trigger.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      closeAllProfileCustomSelects();
    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      if (!wrapper.classList.contains('is-open')) {
        trigger.click();
      }
      const opts = Array.from(menu.querySelectorAll('.pc-select-option'));
      const curIdx = opts.findIndex((o) => o.classList.contains('is-selected'));
      const nextIdx = e.key === 'ArrowDown'
        ? Math.min(opts.length - 1, Math.max(0, curIdx + 1))
        : Math.max(0, curIdx - 1);
      opts[nextIdx]?.focus();
    }
  });

  menu.addEventListener('keydown', (e) => {
    const opts = Array.from(menu.querySelectorAll('.pc-select-option'));
    const idx = opts.indexOf(document.activeElement);
    if (e.key === 'Escape') {
      e.preventDefault();
      closeAllProfileCustomSelects();
      trigger.focus();
    } else if (e.key === 'ArrowDown') {
      e.preventDefault();
      opts[Math.min(opts.length - 1, idx + 1)]?.focus();
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      opts[Math.max(0, idx - 1)]?.focus();
    }
  });

  if (!profileCustomSelectGlobalsBound) {
    profileCustomSelectGlobalsBound = true;
    document.addEventListener('click', (e) => {
      if (!e.target.closest('.pc-custom-select') && !e.target.closest('.pc-select-menu')) {
        closeAllProfileCustomSelects();
      }
    });
    window.addEventListener('resize', () => closeAllProfileCustomSelects());
    document.querySelector('.profile-complete-body')?.addEventListener('scroll', () => closeAllProfileCustomSelects());
  }

  refreshProfileCustomSelect(selectEl);
}

function getDaysInCalendarMonth(month, year) {
  const m = Number(month);
  const y = Number(year) || 2024; // default leap year when year not chosen yet so Feb 29 remains selectable
  if (!m || m < 1 || m > 12) return 31;
  return new Date(y, m, 0).getDate();
}

function populateBirthYearSelect(selectEl, selectedVal = '') {
  if (!selectEl) return;
  const currentYear = new Date().getFullYear();
  let html = '<option value="">Year</option>';
  for (let y = currentYear; y >= 1920; y--) {
    html += `<option value="${y}">${y}</option>`;
  }
  selectEl.innerHTML = html;
  if (selectedVal) selectEl.value = String(selectedVal);
  refreshProfileCustomSelect(selectEl);
}

function syncBirthDateSelect(monthEl, dayEl, yearEl, preferredDay = '') {
  if (!dayEl) return;
  const prevVal = preferredDay !== '' ? String(preferredDay) : dayEl.value;
  const maxDays = getDaysInCalendarMonth(monthEl?.value, yearEl?.value);
  let html = '<option value="">Day</option>';
  for (let d = 1; d <= maxDays; d++) {
    html += `<option value="${d}">${d}</option>`;
  }
  dayEl.innerHTML = html;
  if (prevVal && Number(prevVal) >= 1 && Number(prevVal) <= maxDays) {
    dayEl.value = prevVal;
  }
  refreshProfileCustomSelect(dayEl);
}

function validateEmergencyPhoneNumber(raw) {
  const value = String(raw || '').trim();
  return /^09\d{9}$/.test(value);
}

function openAlumniProfileCompletionModal(prefill = {}, redirectUrl = 'alumni/Main.html') {
  pendingProfileCompletionRedirect = redirectUrl || 'alumni/Main.html';
  const modal = document.getElementById('alumniProfileCompletionModal');
  const sexEl = document.getElementById('completeSex');
  const monthEl = document.getElementById('completeBirthMonth');
  const dayEl = document.getElementById('completeBirthDate');
  const yearEl = document.getElementById('completeBirthYear');
  const emNameEl = document.getElementById('completeEmergencyName');
  const emContactEl = document.getElementById('completeEmergencyContact');
  const alertEl = document.getElementById('profileCompleteAlert');

  if (!modal) {
    window.location.replace(pendingProfileCompletionRedirect);
    return;
  }

  if (alertEl) {
    alertEl.style.display = 'none';
    alertEl.textContent = '';
  }

  populateBirthYearSelect(yearEl, prefill.birth_year || '');
  if (sexEl) {
    sexEl.value = prefill.sex || '';
    refreshProfileCustomSelect(sexEl);
  }
  if (monthEl) {
    monthEl.value = prefill.birth_month ? String(prefill.birth_month) : '';
    refreshProfileCustomSelect(monthEl);
  }
  syncBirthDateSelect(monthEl, dayEl, yearEl, prefill.birth_date ? String(prefill.birth_date) : '');
  if (emNameEl) emNameEl.value = prefill.emergency_contact_name || '';
  if (emContactEl) {
    emContactEl.value = String(prefill.emergency_contact || '').replace(/\D/g, '').slice(0, 11);
  }

  closeAllProfileCustomSelects();
  modal.hidden = false;
  const sexTrigger = sexEl ? profileCustomSelectMap.get(sexEl)?.trigger : null;
  if (sexEl && !sexEl.value) {
    (sexTrigger || sexEl).focus();
  }
}

async function handleProfileCompletionSubmit(event) {
  event.preventDefault();
  const alertEl = document.getElementById('profileCompleteAlert');
  const saveBtn = document.getElementById('saveProfileCompletionBtn');

  const sex = (document.getElementById('completeSex')?.value || '').trim();
  const birthMonth = (document.getElementById('completeBirthMonth')?.value || '').trim();
  const birthDate = (document.getElementById('completeBirthDate')?.value || '').trim();
  const birthYear = (document.getElementById('completeBirthYear')?.value || '').trim();
  const emergencyName = (document.getElementById('completeEmergencyName')?.value || '').trim();
  const emergencyContact = (document.getElementById('completeEmergencyContact')?.value || '').trim();

  if (!['Male', 'Female'].includes(sex)) {
    showAlert(alertEl, 'Please select your Sex (Male or Female).', 'error');
    return;
  }

  const m = Number(birthMonth);
  const d = Number(birthDate);
  const y = Number(birthYear);
  const currentYear = new Date().getFullYear();
  if (!m || !d || !y || m < 1 || m > 12 || y < 1920 || y > currentYear) {
    showAlert(alertEl, 'Please select a valid Birth Month, Birth Date, and Birth Year.', 'error');
    return;
  }

  const checkDate = new Date(y, m - 1, d);
  if (checkDate.getFullYear() !== y || checkDate.getMonth() !== m - 1 || checkDate.getDate() !== d) {
    showAlert(alertEl, 'The selected birthdate is not a valid calendar date.', 'error');
    return;
  }

  const today = new Date();
  today.setHours(0, 0, 0, 0);
  if (checkDate > today) {
    showAlert(alertEl, 'Birthdate cannot be in the future.', 'error');
    return;
  }

  if (!emergencyName) {
    showAlert(alertEl, 'Please enter an Emergency Contact Name.', 'error');
    return;
  }

  if (emergencyName.length > 30) {
    showAlert(alertEl, 'Emergency Contact Name must be 30 characters or fewer.', 'error');
    return;
  }

  if (!validateEmergencyPhoneNumber(emergencyContact)) {
    showAlert(alertEl, 'Emergency Contact Number must be 11 digits starting with 09 (numbers only, e.g. 09171234567).', 'error');
    return;
  }

  // Ask alumni to confirm all entered information before saving & proceeding
  const monthNames = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
  const summaryText = `${sex} · Born ${monthNames[m]} ${d}, ${y} · Emergency: ${emergencyName} (${emergencyContact})`;

  let confirmed = false;
  if (window.ActionConfirm && typeof window.ActionConfirm.basic === 'function') {
    confirmed = await window.ActionConfirm.basic({
      title: 'Confirm Your Information?',
      message: 'Are you sure all the information you entered is correct?',
      record: summaryText,
      confirmText: 'Yes, Confirm & Continue',
      cancelText: 'Review Again',
    });
  } else {
    confirmed = window.confirm(
      `Are you sure you want to confirm this information and proceed?\n\n${summaryText}`
    );
  }

  if (!confirmed) {
    return;
  }

  if (saveBtn) {
    saveBtn.disabled = true;
    saveBtn.textContent = 'Saving...';
  }

  try {
    // Save personal & emergency contact information
    const endpoint = new URL('alumni/complete-personal-info', window.appBaseUrl || window.location.href).toString();
    const res = await fetch(endpoint, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        sex,
        birth_month: m,
        birth_date: d,
        birth_year: y,
        emergency_contact_name: emergencyName,
        emergency_contact: emergencyContact,
      }),
    });

    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      throw new Error(data.message || 'Unable to save personal information.');
    }

    showAlert(alertEl, data.message || 'Personal information saved! Redirecting...', 'success');
    setTimeout(() => {
      window.location.replace(data.redirect || pendingProfileCompletionRedirect || 'alumni/Main.html');
    }, 900);
  } catch (err) {
    showAlert(alertEl, err?.message || 'Unable to save personal information right now.', 'error');
    if (saveBtn) {
      saveBtn.disabled = false;
      saveBtn.textContent = 'Save & Continue to Portal';
    }
  }
}

function initProfileCompletionModalListeners() {
  const form = document.getElementById('alumniProfileCompletionForm');
  const sexEl = document.getElementById('completeSex');
  const monthEl = document.getElementById('completeBirthMonth');
  const dayEl = document.getElementById('completeBirthDate');
  const yearEl = document.getElementById('completeBirthYear');
  const emContactEl = document.getElementById('completeEmergencyContact');

  populateBirthYearSelect(yearEl);
  syncBirthDateSelect(monthEl, dayEl, yearEl);

  [sexEl, monthEl, dayEl, yearEl].forEach((sel) => initProfileCustomSelect(sel));

  monthEl?.addEventListener('change', () => syncBirthDateSelect(monthEl, dayEl, yearEl));
  yearEl?.addEventListener('change', () => syncBirthDateSelect(monthEl, dayEl, yearEl));

  // Enforce numeric-only input up to 11 digits (09XXXXXXXXX format)
  emContactEl?.addEventListener('keydown', (event) => {
    if (event.ctrlKey || event.metaKey || event.altKey) return;
    const allowedKeys = ['Backspace', 'Delete', 'Tab', 'Escape', 'Enter', 'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'];
    if (allowedKeys.includes(event.key)) return;
    if (!/^\d$/.test(event.key)) {
      event.preventDefault();
    }
  });

  emContactEl?.addEventListener('input', (event) => {
    const cleaned = event.target.value.replace(/\D/g, '').slice(0, 11);
    if (event.target.value !== cleaned) {
      event.target.value = cleaned;
    }
  });

  form?.addEventListener('submit', handleProfileCompletionSubmit);
}

let pendingFirstLoginRedirect = 'staff/Dashboard.html';

function updateFirstLoginPasswordChecklist() {
  const pwd = document.getElementById('firstLoginNewPassword')?.value || '';
  const confirm = document.getElementById('firstLoginConfirmPassword')?.value || '';

  const setMet = (id, met) => {
    const el = document.getElementById(id);
    if (el) el.classList.toggle('is-met', Boolean(met));
  };

  setMet('flpRuleLen', pwd.length >= 8);
  setMet('flpRuleUpper', /[A-Z]/.test(pwd));
  setMet('flpRuleNum', /[0-9]/.test(pwd));
  setMet('flpRuleMatch', pwd.length > 0 && pwd === confirm);
}

function openFirstLoginPasswordModal(info = {}) {
  const modal = document.getElementById('firstLoginPasswordModal');
  if (!modal) return;

  pendingFirstLoginRedirect = info.redirect || 'staff/Dashboard.html';
  const roleLabel = String(info.role || '').toLowerCase() === 'coordinator' ? 'Coordinator' : 'Head Admin';
  const displayName = String(info.name || '').trim();
  const subtitleEl = document.getElementById('firstLoginPwdSubtitle');
  if (subtitleEl) {
    subtitleEl.textContent = displayName
      ? `Welcome, ${displayName}! Before accessing your ${roleLabel} portal, please set a new personal password.`
      : `Welcome! Before accessing your ${roleLabel} portal, please replace your temporary password with a personal password.`;
  }

  const alertEl = document.getElementById('firstLoginPwdAlert');
  if (alertEl) {
    alertEl.style.display = 'none';
    alertEl.textContent = '';
  }

  const newPwdEl = document.getElementById('firstLoginNewPassword');
  const confirmEl = document.getElementById('firstLoginConfirmPassword');
  if (newPwdEl) { newPwdEl.value = ''; newPwdEl.type = 'password'; }
  if (confirmEl) { confirmEl.value = ''; confirmEl.type = 'password'; }
  updateFirstLoginPasswordChecklist();

  modal.hidden = false;
  setTimeout(() => { newPwdEl?.focus(); }, 30);
}

async function handleFirstLoginPasswordSubmit(event) {
  event.preventDefault();
  const alertEl = document.getElementById('firstLoginPwdAlert');
  const saveBtn = document.getElementById('saveFirstLoginPasswordBtn');
  const newPassword = document.getElementById('firstLoginNewPassword')?.value || '';
  const confirmPassword = document.getElementById('firstLoginConfirmPassword')?.value || '';

  if (newPassword.length < 8 || !/[A-Z]/.test(newPassword) || !/[0-9]/.test(newPassword)) {
    showAlert(alertEl, 'Password must be at least 8 characters and include at least one uppercase letter and one number.', 'error', 5000);
    return;
  }
  if (newPassword.length > 128) {
    showAlert(alertEl, 'Password must not exceed 128 characters.', 'error', 5000);
    return;
  }
  if (newPassword !== confirmPassword) {
    showAlert(alertEl, 'Passwords do not match.', 'error', 5000);
    return;
  }

  if (saveBtn) {
    saveBtn.disabled = true;
    saveBtn.textContent = 'Saving Password...';
  }

  try {
    const res = await postForm('auth/first-login-password', {
      new_password: newPassword,
      confirm_password: confirmPassword,
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data.success) {
      showAlert(alertEl, data.message || 'Unable to update password. Please try again.', 'error', 5000);
      if (saveBtn) {
        saveBtn.disabled = false;
        saveBtn.textContent = 'Save Password & Continue';
      }
      return;
    }

    showAlert(alertEl, data.message || 'New password saved! Redirecting to your portal...', 'success', 0);
    if (saveBtn) saveBtn.textContent = 'Redirecting...';
    setTimeout(() => {
      window.location.replace(data.redirect || pendingFirstLoginRedirect || 'staff/Dashboard.html');
    }, 900);
  } catch {
    showAlert(alertEl, 'Network error while saving password. Please try again.', 'error', 5000);
    if (saveBtn) {
      saveBtn.disabled = false;
      saveBtn.textContent = 'Save Password & Continue';
    }
  }
}

async function handleFirstLoginSignOut() {
  const btn = document.getElementById('firstLoginSignOutBtn');
  if (btn) { btn.disabled = true; btn.textContent = 'Signing out...'; }
  try {
    await postForm('auth/logout', {});
  } catch {
    // Proceed to reset UI even if offline
  } finally {
    const modal = document.getElementById('firstLoginPasswordModal');
    if (modal) modal.hidden = true;
    if (btn) { btn.disabled = false; btn.textContent = 'Sign Out'; }
    window.pendingFirstLoginPasswordChange = null;
  }
}

function initFirstLoginPasswordModalListeners() {
  const form = document.getElementById('firstLoginPasswordForm');
  const newPwdEl = document.getElementById('firstLoginNewPassword');
  const confirmEl = document.getElementById('firstLoginConfirmPassword');
  const signOutBtn = document.getElementById('firstLoginSignOutBtn');

  form?.addEventListener('submit', handleFirstLoginPasswordSubmit);
  newPwdEl?.addEventListener('input', updateFirstLoginPasswordChecklist);
  confirmEl?.addEventListener('input', updateFirstLoginPasswordChecklist);
  signOutBtn?.addEventListener('click', handleFirstLoginSignOut);

  const wireToggle = (btnId, inputId) => {
    const btn = document.getElementById(btnId);
    const input = document.getElementById(inputId);
    if (!btn || !input) return;
    btn.addEventListener('click', () => {
      const show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.innerHTML = show
        ? '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>'
        : '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>';
    });
  };
  wireToggle('toggleFirstLoginNewPwdBtn', 'firstLoginNewPassword');
  wireToggle('toggleFirstLoginConfirmPwdBtn', 'firstLoginConfirmPassword');
}

function setupEvents() {
  initProfileCompletionModalListeners();
  initFirstLoginPasswordModalListeners();
  if (window.pendingFirstLoginPasswordChange && window.pendingFirstLoginPasswordChange.required) {
    openFirstLoginPasswordModal(window.pendingFirstLoginPasswordChange);
  }
  const loginInnerForm = document.getElementById('loginInnerForm');
  if (loginInnerForm) {
    loginInnerForm.addEventListener('submit', (event) => {
      event.preventDefault();
      handleLogin();
    });
  } else if (loginBtn) {
    loginBtn.addEventListener('click', handleLogin);
  }

  tabButtons.forEach((button) => {
    button.addEventListener('click', () => {
      switchTab(button.dataset.target);
      tabButtons.forEach((b) => b.setAttribute('aria-selected', b === button ? 'true' : 'false'));
    });
  });

  if (openSignupLink) {
    openSignupLink.addEventListener('click', (event) => {
      event.preventDefault();
      loadPsgcAddressData();
      switchTab('signupForm');
    });
  }

  if (backToLoginLink) {
    backToLoginLink.addEventListener('click', (event) => {
      event.preventDefault();
      switchTab('loginForm');
    });
  }

  document.getElementById('loginIdentifier')?.addEventListener('keypress', (event) => {
    if (event.key === 'Enter') handleLogin();
  });

  document.getElementById('loginPassword')?.addEventListener('keypress', (event) => {
    if (event.key === 'Enter') handleLogin();
  });

  // Forgot / Reset Password flow via Supabase Auth
  const forgotAlert = document.getElementById('forgotAlert');
  const resetAlert = document.getElementById('resetAlert');
  let recoveryAccessToken = '';

  const showAuthFormOnly = (targetId, titleText, subtitleText) => {
    forms.forEach((f) => f.classList.toggle('active', f.id === targetId));
    tabButtons.forEach((b) => b.classList.toggle('active', b.dataset.target === targetId));
    const heading = document.getElementById('authHeading');
    const subheading = document.getElementById('authSubheading');
    if (heading && titleText) heading.textContent = titleText;
    if (subheading && subtitleText) subheading.textContent = subtitleText;
  };

  document.getElementById('openForgotPasswordLink')?.addEventListener('click', (event) => {
    event.preventDefault();
    if (forgotAlert) forgotAlert.style.display = 'none';
    showAuthFormOnly('forgotPasswordForm', 'Reset Password', 'We will email you a secure recovery link');
    document.getElementById('forgotEmail')?.focus();
  });

  document.getElementById('backFromForgotLink')?.addEventListener('click', (event) => {
    event.preventDefault();
    showAuthFormOnly('loginForm', 'Welcome Back', 'Please enter your credentials to access your account');
  });

  document.getElementById('backFromResetLink')?.addEventListener('click', (event) => {
    event.preventDefault();
    history.replaceState(null, '', window.location.pathname + window.location.search);
    showAuthFormOnly('loginForm', 'Welcome Back', 'Please enter your credentials to access your account');
  });

  document.getElementById('forgotPasswordBtn')?.addEventListener('click', async () => {
    const email = (document.getElementById('forgotEmail')?.value || '').trim();
    if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) {
      showAlert(forgotAlert, 'Please enter a valid email address.', 'error');
      return;
    }
    const btn = document.getElementById('forgotPasswordBtn');
    if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }
    try {
      const res = await postForm('auth/forgot-password', { email });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || !data.success) {
        showAlert(forgotAlert, data.message || 'Unable to process request right now.', 'error');
      } else {
        showAlert(forgotAlert, data.message || 'If an account exists, a reset link has been sent.', 'success', 0);
      }
    } catch {
      showAlert(forgotAlert, 'Network error. Please try again.', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = 'Send Reset Link'; }
    }
  });

  document.getElementById('resetPasswordBtn')?.addEventListener('click', async () => {
    const password = document.getElementById('resetNewPassword')?.value || '';
    const confirmPassword = document.getElementById('resetConfirmPassword')?.value || '';
    if (password.length < 8 || !/[A-Z]/.test(password) || !/\d/.test(password)) {
      showAlert(resetAlert, 'Password must be at least 8 characters and include an uppercase letter and a number.', 'error');
      return;
    }
    if (password !== confirmPassword) {
      showAlert(resetAlert, 'Passwords do not match.', 'error');
      return;
    }
    const btn = document.getElementById('resetPasswordBtn');
    if (btn) { btn.disabled = true; btn.textContent = 'Updating...'; }
    try {
      const res = await postForm('auth/reset-password', {
        access_token: recoveryAccessToken,
        password,
        confirm_password: confirmPassword,
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok || !data.success) {
        showAlert(resetAlert, data.message || 'Unable to update password.', 'error');
      } else {
        showAlert(resetAlert, data.message || 'Password updated! Redirecting to sign in...', 'success', 0);
        history.replaceState(null, '', window.location.pathname + window.location.search);
        recoveryAccessToken = '';
        setTimeout(() => {
          showAuthFormOnly('loginForm', 'Welcome Back', 'Please enter your credentials to access your account');
        }, 1600);
      }
    } catch {
      showAlert(resetAlert, 'Network error. Please try again.', 'error');
    } finally {
      if (btn) { btn.disabled = false; btn.textContent = 'Update Password'; }
    }
  });

  // Auto-open Reset Password form (or show recovery error) when arriving via Supabase Auth recovery link hash
  if (window.location.hash) {
    const hashParams = new URLSearchParams(window.location.hash.replace(/^#/, ''));
    const hashType = hashParams.get('type') || '';
    const token = hashParams.get('access_token') || '';
    const hashError = hashParams.get('error') || '';
    const hashErrorDesc = hashParams.get('error_description') || '';

    if (hashType === 'recovery' && token) {
      recoveryAccessToken = token;
      if (window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState(null, document.title, window.location.pathname + window.location.search);
      }
      showAuthFormOnly('resetPasswordForm', 'Set New Password', 'Complete your password recovery');
    } else if (hashError) {
      if (window.history && typeof window.history.replaceState === 'function') {
        window.history.replaceState(null, document.title, window.location.pathname + window.location.search);
      }
      showAuthFormOnly('forgotPasswordForm', 'Reset Password', 'Request a new password recovery link');
      showAlert(
        forgotAlert,
        hashErrorDesc
          ? `${hashErrorDesc}. Please request a new password reset link.`
          : 'Your password reset link is invalid or has expired. Please request a new one.',
        'error',
        0
      );
    }
  }
}

renderStep();
restorePersistedRateLimitTimers();
loadPsgcAddressData();
checkServerOtpStatus();
setupEvents();
