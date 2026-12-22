/* ============================================================================
   USTP Alumni Tracer — System-Wide Frontend Input Capitalization Utility
   Exposes window.TextStandardizer and automatically formats applicable text
   inputs on blur, paste, and form submission across all 4 user portals and
   the login/registration page — without interrupting typing or jumping cursors.

   Rules:
   - person   : Title Case for person names (First, Middle, Staff Last, Payer, Emergency Contact)
   - title    : Title Case for colleges, departments, campuses, companies, job titles, events, titles
   - upper    : FULL UPPERCASE for Alumni Surnames (MANDATORY) and institutional abbreviations
   - sentence : Sentence Case for long descriptions, news content, event details, notes
   - preserve : Untouched (emails, passwords, URLs, refs, IDs, OTPs, search boxes, phone numbers)
   ============================================================================ */
(function initTextStandardizer(global) {
    'use strict';

    if (global.TextStandardizer && global.TextStandardizer.__initialized) {
        return;
    }

    const KNOWN_ACRONYMS = new Set([
        'USTP', 'BS', 'BA', 'MS', 'MA', 'IT', 'CS', 'HR', 'CEO', 'CFO', 'CTO', 'COO', 'VP',
        'COE', 'CSM', 'CITC', 'CEA', 'COT', 'CSTE', 'COA', 'CET',
        'BSIT', 'BSCS', 'BSIS', 'BSCE', 'BSEE', 'BSME', 'BSA', 'BSED', 'BEED', 'BSBA', 'BSHM', 'BSTM', 'BSAE',
        'PH', 'ID', 'AI', 'UI', 'UX', 'QA', 'API', 'LGU', 'BPO',
        'CHED', 'DOST', 'DICT', 'DEPED', 'DPWH', 'DOH', 'PNP', 'AFP', 'HRIS', 'RA',
        'II', 'III', 'IV',
    ]);

    const LOWERCASE_CONNECTORS = new Set([
        'of', 'in', 'and', 'for', 'to', 'at', 'by', 'on', 'the', 'a', 'an', 'or', 'as',
        'with', 'from', 'into', 'per', 'via',
        'de', 'del', 'la', 'las', 'los', 'ng', 'sa',
    ]);

    const KNOWN_SUFFIXES = {
        jr: 'Jr.', 'jr.': 'Jr.',
        sr: 'Sr.', 'sr.': 'Sr.',
        ii: 'II', iii: 'III', iv: 'IV', v: 'V', vi: 'VI', vii: 'VII',
        phd: 'PhD', 'ph.d.': 'Ph.D.', md: 'MD', 'm.d.': 'M.D.',
        cpa: 'CPA', lpt: 'LPT', rn: 'RN', rce: 'RCE', ree: 'REE', rme: 'RME',
        engr: 'Engr.', 'engr.': 'Engr.', atty: 'Atty.', 'atty.': 'Atty.',
        dr: 'Dr.', 'dr.': 'Dr.',
    };

    const PRESERVE_IDS = new Set([
        'loginIdentifier', 'loginPassword', 'forgotEmail', 'resetNewPassword', 'resetConfirmPassword',
        'firstLoginNewPassword', 'firstLoginConfirmPassword',
        'signupEmail', 'signupOtpCode', 'signupPassword', 'signupConfirmPassword', 'signupContactNumber',
        'completeEmergencyContact',
        'profileAlumniId', 'profileEmail', 'profileContactNumber', 'profileEmergencyContact', 'profileGraduationYear',
        'adminEmail', 'adminPassword',
        'coordinatorEmail', 'coordinatorPassword',
        'staffNewsLink',
        'modalStudentNumber', 'modalPayerEmail', 'modalTransactionRef', 'modalChannelRef',
        'alumniGraduationYear', 'alumniYear', 'batchGraduationYear', 'importBatchYear',
        'gvAcPhraseInput', 'hrdPasswordInput', 'hrdConfirmInput',
        'devCmdInput',
    ]);

    const UPPER_IDS = new Set([
        // Alumni Surname inputs (MANDATORY FULL UPPERCASE)
        'signupLastName', 'alumniLastName', 'profileLastName',
        // Institutional Abbreviations / Codes
        'campusAbbreviation', 'collegeAbbreviation', 'departmentAbbreviation',
        'batchManualCollegeAbbr', 'batchManualDeptAbbr',
    ]);

    const PERSON_IDS = new Set([
        'signupFirstName', 'alumniFirstName', 'alumniName', 'profileFirstName',
        'completeEmergencyName', 'profileEmergencyContactName',
        'adminFirstName', 'adminLastName',
        'coordinatorFirstName', 'coordinatorMiddleName', 'coordinatorLastName',
        'modalPayerName',
    ]);

    const SUFFIX_IDS = new Set([
        'signupCustomSuffix', 'alumniCustomSuffix', 'profileSuffix', 'coordinatorSuffix',
    ]);

    const TITLE_IDS = new Set([
        'campusSchoolName', 'campusName',
        'collegeName', 'batchManualCollegeName',
        'departmentName', 'batchManualDeptName', 'batchManualDeptCollege',
        'alumniCollege', 'alumniCourse', 'profileCampus', 'profileCollege', 'profileCourse',
        'eventName', 'eventLocation', 'coordEventName', 'coordEventLocation',
        'staffNewsTitle',
        'modalCustomPurposeName',
        'wizardFormName', 'wizardNewCategoryName', 'wizardPromptCategoryNameInput',
    ]);

    const SENTENCE_IDS = new Set([
        'eventDescription', 'coordEventDescription',
        'staffNewsContent',
        'wizardFormDetails',
        'modalNotes', 'revNotes',
        'reviewCommentTextarea',
        'resNoteInput',
    ]);

    function collapseSpaces(val) {
        return String(val ?? '').trim().replace(/\s+/g, ' ');
    }

    function toAlumniSurname(val) {
        const clean = collapseSpaces(val);
        return clean ? clean.toUpperCase() : '';
    }

    function toUppercaseCode(val) {
        const clean = collapseSpaces(val);
        return clean ? clean.toUpperCase() : '';
    }

    function formatSingleSegment(segment, preserveAcronyms, inputHasLowercase, allowLowercaseConnector = false) {
        const match = segment.match(/^([^0-9A-Za-z\u00C0-\u024F]*)(.*?)([^0-9A-Za-z\u00C0-\u024F]*)$/);
        if (!match) return segment;
        const [, lead, core, trail] = match;
        if (!core) return segment;

        if (preserveAcronyms) {
            const upperCore = core.toUpperCase();
            if (inputHasLowercase && /^[A-Z]{2,6}$/.test(core)) {
                return lead + core + trail;
            }
            if (KNOWN_ACRONYMS.has(upperCore) && /^[A-Za-z]{2,6}$/.test(core) && core === upperCore) {
                return lead + upperCore + trail;
            }
        }

        const lower = core.toLowerCase();
        if (allowLowercaseConnector && !lead && LOWERCASE_CONNECTORS.has(lower)) {
            return lower + trail;
        }

        if (core.includes("'")) {
            const parts = core.split("'").map((ap, idx) => {
                if (!ap) return '';
                const apLower = ap.toLowerCase();
                if (idx > 0 && ['s', 't', 're', 've', 'll', 'd', 'm'].includes(apLower)) {
                    return apLower;
                }
                return apLower.charAt(0).toUpperCase() + apLower.slice(1);
            });
            return lead + parts.join("'") + trail;
        }

        return lead + lower.charAt(0).toUpperCase() + lower.slice(1) + trail;
    }

    function formatTitleTokens(val, preserveAcronyms, lowercaseConnectors = false) {
        const clean = collapseSpaces(val);
        if (!clean) return '';
        const hasLowercase = /[a-z\u00DF-\u00F6\u00F8-\u00FF]/.test(clean);
        const words = clean.split(' ');
        const lastIdx = words.length - 1;

        return words.map((word, idx) => {
            if (!word) return '';
            if (/^(https?:\/\/|www\.|[^\s@]+@[^\s@]+\.[^\s@]+)/i.test(word)) {
                return word;
            }
            const prevWord = idx > 0 ? words[idx - 1] : '';
            const afterColonOrDash = Boolean(prevWord && /[:—–-]$/.test(prevWord));
            const allowLowercaseConnector = lowercaseConnectors && idx > 0 && idx < lastIdx && !afterColonOrDash;

            const parts = word.split(/([-\/\(\[])/);
            const isCompound = parts.length > 1;
            return parts.map((part) => {
                if (!part || part === '-' || part === '/' || part === '(' || part === '[') {
                    return part;
                }
                return formatSingleSegment(part, preserveAcronyms, hasLowercase, allowLowercaseConnector && !isCompound);
            }).join('');
        }).join(' ');
    }

    function toPersonTitleCase(val) {
        return formatTitleTokens(val, false, false);
    }

    function toTitleCase(val, preserveAcronyms = true) {
        return formatTitleTokens(val, preserveAcronyms, true);
    }

    function toSentenceCase(val) {
        const raw = String(val ?? '').replace(/\r\n|\r/g, '\n').trim();
        if (!raw) return '';

        return raw.split('\n').map((line) => {
            const trimmed = line.trim();
            if (!trimmed) return '';
            let collapsed = trimmed.replace(/[ \t]+/g, ' ');
            if (/^(https?:\/\/|www\.|[^\s@]+@[^\s@]+\.[^\s@]+)/i.test(collapsed)) {
                return collapsed;
            }
            collapsed = collapsed.replace(/^([^0-9A-Za-z\u00C0-\u024F]*)([a-z\u00DF-\u00F6\u00F8-\u00FF])/, (_, lead, ch) => lead + ch.toUpperCase());
            collapsed = collapsed.replace(/([.!?]\s+)(["'\(\[]*)([a-z\u00DF-\u00F6\u00F8-\u00FF])/g, (_, sep, open, ch) => sep + open + ch.toUpperCase());
            return collapsed;
        }).join('\n');
    }

    function formatSuffix(val) {
        const clean = collapseSpaces(val);
        if (!clean || clean.toLowerCase() === 'none') return '';
        const lower = clean.toLowerCase();
        if (KNOWN_SUFFIXES[lower]) return KNOWN_SUFFIXES[lower];
        return toTitleCase(clean, true);
    }

    /**
     * Resolve which capitalization mode applies to an input/textarea element.
     * Returns: 'upper' | 'person' | 'title' | 'sentence' | 'suffix' | 'preserve'
     */
    function resolveRule(el) {
        if (!el || (el.tagName !== 'INPUT' && el.tagName !== 'TEXTAREA')) {
            return 'preserve';
        }
        if (el.readOnly || el.disabled) {
            return 'preserve';
        }

        const explicit = (el.getAttribute('data-case') || '').trim().toLowerCase();
        if (explicit === 'preserve' || explicit === 'none' || explicit === 'off') return 'preserve';
        if (explicit === 'upper' || explicit === 'uppercase' || explicit === 'surname') return 'upper';
        if (explicit === 'person' || explicit === 'name') return 'person';
        if (explicit === 'title') return 'title';
        if (explicit === 'sentence') return 'sentence';
        if (explicit === 'suffix') return 'suffix';

        const type = (el.getAttribute('type') || (el.tagName === 'TEXTAREA' ? 'textarea' : 'text')).toLowerCase();
        if (!['text', 'textarea'].includes(type)) {
            // Strictly preserve email, password, url, tel, search, number, date, hidden, etc.
            return 'preserve';
        }

        const id = (el.id || '').trim();
        if (PRESERVE_IDS.has(id)) return 'preserve';
        if (UPPER_IDS.has(id)) return 'upper';
        if (PERSON_IDS.has(id)) return 'person';
        if (SUFFIX_IDS.has(id)) return 'suffix';
        if (TITLE_IDS.has(id)) return 'title';
        if (SENTENCE_IDS.has(id)) return 'sentence';

        // Exclude search / filter / confirmation / command palette inputs
        const idNamePh = `${id} ${el.name || ''} ${el.className || ''} ${el.placeholder || ''}`.toLowerCase();
        if (/\b(search|filter|cmd|command|confirm|phrase|otp|token|password|email|e-mail|url|link|ref|reference|student_number|alumni_id)\b/.test(idNamePh)) {
            return 'preserve';
        }

        // Dynamic survey answer fields (Alumni SurveyRespond & Staff proxy response)
        const qLabel = (el.getAttribute('data-question-text') || el.getAttribute('aria-label') || '').toLowerCase();
        const aKey = (el.getAttribute('data-analytics-key') || '').toLowerCase();
        const surveyCtx = `${aKey} ${qLabel}`.trim();
        if (surveyCtx) {
            if (/\b(email|e-mail|website|url|link|password|reference|id\s*number|student\s*id|alumni\s*id|contact|phone|mobile)\b/.test(surveyCtx)) {
                return 'preserve';
            }
            if (/\b(last\s*name|surname|family\s*name)\b/.test(surveyCtx)) {
                return 'upper';
            }
            if (/\b(company|employer|organization|workplace|office|agency|business|job\s*title|job\s*position|position|occupation|designation|industry|sector|municipality|city|province|barangay|country|location|address|institution|school|university|degree|program|course|first\s*name|middle\s*name|full\s*name)\b/.test(surveyCtx)) {
                return 'title';
            }
            return el.tagName === 'TEXTAREA' ? 'sentence' : 'sentence';
        }

        // Dynamic survey builder inputs inside StaffCommon.js
        if (el.closest && el.closest('.survey-builder, #wizardCategoriesContainer, #surveyBuilderModal')) {
            if (el.tagName === 'TEXTAREA') return 'sentence';
            return 'sentence';
        }

        return 'preserve';
    }

    function applyValueByRule(value, rule) {
        if (value === null || value === undefined) return '';
        const str = String(value);
        if (!str.trim()) return '';
        switch (rule) {
            case 'upper': return toAlumniSurname(str);
            case 'person': return toPersonTitleCase(str);
            case 'title': return toTitleCase(str, true);
            case 'sentence': return toSentenceCase(str);
            case 'suffix': return formatSuffix(str);
            default: return str;
        }
    }

    function applyMobileHints(el) {
        const rule = resolveRule(el);
        if (rule === 'preserve') return;
        if (rule === 'upper') {
            el.setAttribute('autocapitalize', 'characters');
            el.classList.add('ts-uppercase-visual');
        } else if (rule === 'person' || rule === 'title') {
            el.setAttribute('autocapitalize', 'words');
        } else if (rule === 'sentence') {
            el.setAttribute('autocapitalize', 'sentences');
        }
    }

    function formatInput(el) {
        const rule = resolveRule(el);
        if (rule === 'preserve') return false;
        const before = el.value;
        if (before === '') return false;
        const after = applyValueByRule(before, rule);
        if (after !== before) {
            el.value = after;
            return true;
        }
        return false;
    }

    function formatForm(container) {
        const root = container || document;
        root.querySelectorAll('input, textarea').forEach((el) => {
            formatInput(el);
        });
    }

    function injectVisualStyle() {
        if (document.getElementById('tsVisualStyle')) return;
        const style = document.createElement('style');
        style.id = 'tsVisualStyle';
        style.textContent = '.ts-uppercase-visual { text-transform: uppercase; }';
        (document.head || document.documentElement).appendChild(style);
    }

    function bindGlobalDelegation() {
        injectVisualStyle();

        // Hint existing inputs for mobile keyboards & visual uppercase feedback
        document.querySelectorAll('input, textarea').forEach(applyMobileHints);

        // Observe dynamically rendered modals, signup wizard steps, and survey questions
        if (typeof MutationObserver !== 'undefined' && document.body) {
            const observer = new MutationObserver((mutations) => {
                for (const m of mutations) {
                    for (const node of m.addedNodes) {
                        if (node.nodeType !== 1) continue;
                        if (node.tagName === 'INPUT' || node.tagName === 'TEXTAREA') {
                            applyMobileHints(node);
                        } else if (node.querySelectorAll) {
                            node.querySelectorAll('input, textarea').forEach(applyMobileHints);
                        }
                    }
                }
            });
            observer.observe(document.body, { childList: true, subtree: true });
        }

        // Apply hints lazily on focus in case an element was inserted before observer attached
        document.addEventListener('focus', (e) => {
            if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA')) {
                applyMobileHints(e.target);
            }
        }, true);

        // Format cleanly when input loses focus (never interrupts typing or cursor position)
        document.addEventListener('blur', (e) => {
            if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA')) {
                const changed = formatInput(e.target);
                if (changed) {
                    e.target.dispatchEvent(new Event('input', { bubbles: true }));
                }
            }
        }, true);

        // Format pasted text immediately after browser inserts it while preserving caret end
        document.addEventListener('paste', (e) => {
            const target = e.target;
            if (!target || (target.tagName !== 'INPUT' && target.tagName !== 'TEXTAREA')) return;
            const rule = resolveRule(target);
            if (rule === 'preserve') return;
            setTimeout(() => {
                const changed = formatInput(target);
                if (changed) {
                    target.dispatchEvent(new Event('input', { bubbles: true }));
                }
            }, 0);
        }, true);

        // Guarantee every input inside a form is standardized right before native submit
        document.addEventListener('submit', (e) => {
            if (e.target && e.target.querySelectorAll) {
                formatForm(e.target);
            }
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindGlobalDelegation);
    } else {
        bindGlobalDelegation();
    }

    global.TextStandardizer = {
        __initialized: true,
        collapseSpaces,
        toAlumniSurname,
        toUppercaseCode,
        toPersonTitleCase,
        toTitleCase,
        toSentenceCase,
        formatSuffix,
        resolveRule,
        formatInput,
        formatForm,
    };
})(window);
