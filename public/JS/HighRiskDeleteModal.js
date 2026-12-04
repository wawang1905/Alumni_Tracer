/* ==========================================================================
   GradVision — High-Risk 3-Step Deletion Confirmation Modal (Head Admin)
   Step 1: Deletion Warning (Record Type + Exact Name + Irreversibility)
   Step 2: Server-Side Account Password Verification (Never cached/stored)
   Step 3: Exact Case-Sensitive "DELETE" Typed Confirmation + Final Execution
   ========================================================================== */
(function (global) {
    'use strict';

    if (global.HighRiskDeleteModal) {
        return;
    }

    const TYPE_LABELS = {
        college: 'College',
        department: 'Department',
        batch: 'Graduation Batch',
    };

    function escapeHtml(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function resolveUrl(relativePath) {
        return new URL(`../${String(relativePath).replace(/^\/+/, '')}`, window.location.href).toString();
    }

    function ensureStylesInjected() {
        if (document.getElementById('hrdModalStyles')) return;
        const style = document.createElement('style');
        style.id = 'hrdModalStyles';
        style.textContent = `
            .hrd-backdrop {
                position: fixed;
                inset: 0;
                z-index: 10050;
                background: rgba(15, 23, 42, 0.62);
                backdrop-filter: blur(3px);
                display: flex;
                align-items: center;
                justify-content: center;
                padding: 16px;
            }
            .hrd-dialog {
                width: min(500px, 100%);
                background: #ffffff;
                border-radius: 14px;
                border: 1px solid #fecaca;
                box-shadow: 0 24px 60px rgba(15, 23, 42, 0.28);
                overflow: hidden;
                font-family: var(--font-primary, system-ui, -apple-system, sans-serif);
                animation: sk-fade-in 0.18s ease-out;
            }
            .hrd-header {
                background: linear-gradient(135deg, #fef2f2 0%, #fff1f2 100%);
                border-bottom: 1px solid #fecaca;
                padding: 18px 22px;
                display: flex;
                align-items: flex-start;
                justify-content: space-between;
                gap: 12px;
            }
            .hrd-title-wrap {
                display: flex;
                align-items: flex-start;
                gap: 12px;
            }
            .hrd-icon {
                width: 40px;
                height: 40px;
                border-radius: 10px;
                background: #dc2626;
                color: #ffffff;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 1.05rem;
                flex-shrink: 0;
            }
            .hrd-badge {
                display: inline-block;
                font-size: 0.7rem;
                font-weight: 700;
                letter-spacing: 0.06em;
                text-transform: uppercase;
                color: #b91c1c;
                background: #fee2e2;
                padding: 2px 8px;
                border-radius: 999px;
                margin-bottom: 4px;
            }
            .hrd-title {
                margin: 0;
                font-size: 1.05rem;
                font-weight: 700;
                color: #111827;
            }
            .hrd-close {
                background: transparent;
                border: none;
                color: #64748b;
                font-size: 1.1rem;
                cursor: pointer;
                padding: 4px 6px;
                border-radius: 6px;
            }
            .hrd-close:hover { background: rgba(15, 23, 42, 0.06); color: #111827; }
            .hrd-steps {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 8px;
                padding: 12px 22px;
                background: #f8fafc;
                border-bottom: 1px solid #e2e8f0;
            }
            .hrd-step-pill {
                font-size: 0.74rem;
                font-weight: 600;
                color: #64748b;
                display: flex;
                align-items: center;
                gap: 6px;
            }
            .hrd-step-pill .hrd-step-num {
                width: 20px;
                height: 20px;
                border-radius: 50%;
                background: #e2e8f0;
                color: #475569;
                display: inline-flex;
                align-items: center;
                justify-content: center;
                font-size: 0.7rem;
                font-weight: 700;
                flex-shrink: 0;
            }
            .hrd-step-pill.is-active { color: #b91c1c; }
            .hrd-step-pill.is-active .hrd-step-num { background: #dc2626; color: #ffffff; }
            .hrd-step-pill.is-done { color: #15803d; }
            .hrd-step-pill.is-done .hrd-step-num { background: #16a34a; color: #ffffff; }
            .hrd-body {
                padding: 20px 22px;
                display: flex;
                flex-direction: column;
                gap: 14px;
            }
            .hrd-record-box {
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                border-radius: 10px;
                padding: 12px 14px;
                display: flex;
                flex-direction: column;
                gap: 4px;
            }
            .hrd-record-type {
                font-size: 0.72rem;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                color: #64748b;
            }
            .hrd-record-name {
                font-size: 0.98rem;
                font-weight: 700;
                color: #0f172a;
                word-break: break-word;
            }
            .hrd-warning-list {
                margin: 0;
                padding: 12px 14px 12px 30px;
                background: #fffbeb;
                border: 1px solid #fde68a;
                border-radius: 10px;
                color: #92400e;
                font-size: 0.85rem;
                line-height: 1.5;
            }
            .hrd-field {
                display: flex;
                flex-direction: column;
                gap: 6px;
            }
            .hrd-label {
                font-size: 0.84rem;
                font-weight: 600;
                color: #1e293b;
            }
            .hrd-input {
                width: 100%;
                padding: 10px 12px;
                border: 1px solid #cbd5e1;
                border-radius: 8px;
                font-size: 0.92rem;
                outline: none;
                transition: border-color 0.15s, box-shadow 0.15s;
            }
            .hrd-input:focus {
                border-color: #dc2626;
                box-shadow: 0 0 0 3px rgba(220, 38, 38, 0.12);
            }
            .hrd-hint {
                font-size: 0.78rem;
                color: #64748b;
            }
            .hrd-hint.is-valid { color: #15803d; font-weight: 600; }
            .hrd-hint.is-invalid { color: #b91c1c; font-weight: 600; }
            .hrd-error {
                background: #fef2f2;
                border: 1px solid #fecaca;
                color: #b91c1c;
                border-radius: 8px;
                padding: 10px 12px;
                font-size: 0.84rem;
                line-height: 1.45;
                display: none;
            }
            .hrd-error.is-visible { display: block; }
            .hrd-footer {
                padding: 14px 22px;
                background: #f8fafc;
                border-top: 1px solid #e2e8f0;
                display: flex;
                align-items: center;
                justify-content: flex-end;
                gap: 10px;
            }
            .hrd-btn {
                padding: 9px 16px;
                border-radius: 8px;
                font-size: 0.86rem;
                font-weight: 600;
                cursor: pointer;
                border: 1px solid transparent;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                transition: background-color 0.15s, opacity 0.15s;
            }
            .hrd-btn:disabled {
                opacity: 0.52;
                cursor: not-allowed;
            }
            .hrd-btn-cancel {
                background: #ffffff;
                border-color: #cbd5e1;
                color: #334155;
            }
            .hrd-btn-cancel:hover:not(:disabled) { background: #f1f5f9; }
            .hrd-btn-primary {
                background: #1e4a76;
                color: #ffffff;
            }
            .hrd-btn-primary:hover:not(:disabled) { background: #163759; }
            .hrd-btn-danger {
                background: #dc2626;
                color: #ffffff;
            }
            .hrd-btn-danger:hover:not(:disabled) { background: #b91c1c; }
            .btn-table-delete {
                display: inline-flex;
                align-items: center;
                gap: 5px;
                padding: 6px 11px;
                border-radius: 7px;
                border: 1px solid #fecaca;
                background: #fef2f2;
                color: #b91c1c;
                font-size: 0.78rem;
                font-weight: 600;
                cursor: pointer;
                transition: background-color 0.15s, color 0.15s, border-color 0.15s;
            }
            .btn-table-delete:hover {
                background: #dc2626;
                border-color: #dc2626;
                color: #ffffff;
            }
            @media (max-width: 520px) {
                .hrd-steps { grid-template-columns: 1fr; gap: 4px; }
                .hrd-footer { flex-direction: column-reverse; }
                .hrd-btn { width: 100%; justify-content: center; }
            }
        `;
        document.head.appendChild(style);
    }

    /**
     * Open the 3-step high-risk deletion modal.
     * options: {
     *   recordType: 'college' | 'department' | 'batch',
     *   recordId: string | number,
     *   recordName: string,
     *   deleteUrl: string,
     *   onSuccess?: (result) => void
     * }
     */
    function open(options) {
        ensureStylesInjected();

        const recordType = String(options.recordType || '').toLowerCase();
        const typeLabel = TYPE_LABELS[recordType] || 'Record';
        const recordId = String(options.recordId ?? '').trim();
        const recordName = String(options.recordName || recordId).trim();
        const deleteUrl = String(options.deleteUrl || '');

        let currentStep = 1;
        let verificationToken = '';
        let isBusy = false;

        return new Promise((resolve) => {
            const backdrop = document.createElement('div');
            backdrop.className = 'hrd-backdrop';
            backdrop.setAttribute('role', 'dialog');
            backdrop.setAttribute('aria-modal', 'true');
            backdrop.setAttribute('aria-labelledby', 'hrdModalTitle');

            backdrop.innerHTML = `
                <div class="hrd-dialog">
                    <div class="hrd-header">
                        <div class="hrd-title-wrap">
                            <span class="hrd-icon" aria-hidden="true"><i class="fas fa-triangle-exclamation"></i></span>
                            <div>
                                <span class="hrd-badge">High-Risk Action</span>
                                <h3 class="hrd-title" id="hrdModalTitle">Delete ${escapeHtml(typeLabel)}</h3>
                            </div>
                        </div>
                        <button type="button" class="hrd-close" data-hrd-cancel aria-label="Close modal">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                    <div class="hrd-steps" aria-label="Confirmation steps">
                        <div class="hrd-step-pill is-active" data-hrd-step-pill="1">
                            <span class="hrd-step-num">1</span> Warning
                        </div>
                        <div class="hrd-step-pill" data-hrd-step-pill="2">
                            <span class="hrd-step-num">2</span> Password
                        </div>
                        <div class="hrd-step-pill" data-hrd-step-pill="3">
                            <span class="hrd-step-num">3</span> Type DELETE
                        </div>
                    </div>
                    <div class="hrd-body">
                        <div class="hrd-record-box">
                            <span class="hrd-record-type">${escapeHtml(typeLabel)} to Delete</span>
                            <span class="hrd-record-name">${escapeHtml(recordName)}</span>
                        </div>
                        <div class="hrd-error" data-hrd-error role="alert"></div>

                        <!-- Step 1: Warning -->
                        <div data-hrd-pane="1">
                            <ul class="hrd-warning-list">
                                <li>Deleting this <strong>${escapeHtml(typeLabel.toLowerCase())}</strong> may affect connected academic structure and records.</li>
                                <li>Records with dependent alumni, departments, coordinators, or payments will be protected and blocked from deletion.</li>
                                <li><strong>This action is permanent and cannot be undone.</strong></li>
                            </ul>
                        </div>

                        <!-- Step 2: Password Verification -->
                        <div data-hrd-pane="2" style="display:none;">
                            <div class="hrd-field">
                                <label class="hrd-label" for="hrdPasswordInput">Enter your current Head Admin password</label>
                                <input type="password" id="hrdPasswordInput" class="hrd-input" autocomplete="current-password" placeholder="Enter your account password">
                                <span class="hrd-hint">Your password is verified securely on the server and is never stored.</span>
                            </div>
                        </div>

                        <!-- Step 3: Typed DELETE Confirmation -->
                        <div data-hrd-pane="3" style="display:none;">
                            <div class="hrd-field">
                                <label class="hrd-label" for="hrdConfirmInput">Type <strong>DELETE</strong> (exact, all uppercase) to confirm</label>
                                <input type="text" id="hrdConfirmInput" class="hrd-input" autocomplete="off" spellcheck="false" placeholder="Type DELETE">
                                <span class="hrd-hint" data-hrd-confirm-hint>Must match DELETE exactly with no extra spaces.</span>
                            </div>
                        </div>
                    </div>
                    <div class="hrd-footer">
                        <button type="button" class="hrd-btn hrd-btn-cancel" data-hrd-cancel>Cancel</button>
                        <button type="button" class="hrd-btn hrd-btn-primary" data-hrd-next>Continue</button>
                        <button type="button" class="hrd-btn hrd-btn-primary" data-hrd-verify style="display:none;">Verify Password</button>
                        <button type="button" class="hrd-btn hrd-btn-danger" data-hrd-delete style="display:none;" disabled>Delete Permanently</button>
                    </div>
                </div>
            `;

            document.body.appendChild(backdrop);

            const errorBox = backdrop.querySelector('[data-hrd-error]');
            const passwordInput = backdrop.querySelector('#hrdPasswordInput');
            const confirmInput = backdrop.querySelector('#hrdConfirmInput');
            const confirmHint = backdrop.querySelector('[data-hrd-confirm-hint]');
            const nextBtn = backdrop.querySelector('[data-hrd-next]');
            const verifyBtn = backdrop.querySelector('[data-hrd-verify]');
            const deleteBtn = backdrop.querySelector('[data-hrd-delete]');
            const cancelBtns = backdrop.querySelectorAll('[data-hrd-cancel]');

            function showError(msg) {
                if (!errorBox) return;
                errorBox.textContent = msg || 'An unexpected error occurred.';
                errorBox.classList.add('is-visible');
            }

            function clearError() {
                if (!errorBox) return;
                errorBox.textContent = '';
                errorBox.classList.remove('is-visible');
            }

            function setStep(step) {
                currentStep = step;
                clearError();
                backdrop.querySelectorAll('[data-hrd-pane]').forEach((pane) => {
                    pane.style.display = Number(pane.dataset.hrdPane) === step ? '' : 'none';
                });
                backdrop.querySelectorAll('[data-hrd-step-pill]').forEach((pill) => {
                    const num = Number(pill.dataset.hrdStepPill);
                    pill.classList.toggle('is-active', num === step);
                    pill.classList.toggle('is-done', num < step);
                });
                nextBtn.style.display = step === 1 ? '' : 'none';
                verifyBtn.style.display = step === 2 ? '' : 'none';
                deleteBtn.style.display = step === 3 ? '' : 'none';

                if (step === 2 && passwordInput) {
                    passwordInput.value = '';
                    passwordInput.focus();
                } else if (step === 3 && confirmInput) {
                    confirmInput.value = '';
                    deleteBtn.disabled = true;
                    confirmInput.focus();
                }
            }

            function cleanup() {
                if (passwordInput) passwordInput.value = '';
                document.removeEventListener('keydown', onKeyDown);
                backdrop.remove();
            }

            async function handleCancel() {
                if (isBusy) return;
                cleanup();
                // Fire-and-forget audit log for cancelled deletion attempt
                fetch(resolveUrl('staff/high-risk-delete/log-cancel'), {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                    body: JSON.stringify({ recordType, recordId, recordName }),
                }).catch(() => {});
                resolve({ deleted: false, cancelled: true });
            }

            function onKeyDown(e) {
                if (e.key === 'Escape' && !isBusy) {
                    handleCancel();
                }
            }
            document.addEventListener('keydown', onKeyDown);

            cancelBtns.forEach((btn) => btn.addEventListener('click', handleCancel));

            nextBtn.addEventListener('click', () => {
                if (isBusy) return;
                setStep(2);
            });

            async function handleVerifyPassword() {
                if (isBusy) return;
                clearError();
                const pwd = passwordInput ? passwordInput.value : '';
                if (!pwd) {
                    showError('Please enter your current account password.');
                    if (passwordInput) passwordInput.focus();
                    return;
                }

                isBusy = true;
                verifyBtn.disabled = true;
                verifyBtn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Verifying...';

                try {
                    const res = await fetch(resolveUrl('staff/high-risk-delete/verify-password'), {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                        body: JSON.stringify({
                            password: pwd,
                            recordType,
                            recordId,
                            recordName,
                        }),
                    });
                    const data = await res.json().catch(() => ({}));
                    if (passwordInput) passwordInput.value = '';

                    if (!res.ok || !data.success || !data.verificationToken) {
                        showError(data.message || 'Password verification failed. Please try again.');
                        if (passwordInput) passwordInput.focus();
                        return;
                    }

                    verificationToken = String(data.verificationToken);
                    setStep(3);
                } catch {
                    if (passwordInput) passwordInput.value = '';
                    showError('Unable to verify password right now. Please check your connection and try again.');
                } finally {
                    isBusy = false;
                    verifyBtn.disabled = false;
                    verifyBtn.textContent = 'Verify Password';
                }
            }

            verifyBtn.addEventListener('click', handleVerifyPassword);
            if (passwordInput) {
                passwordInput.addEventListener('keydown', (e) => {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        handleVerifyPassword();
                    }
                });
            }

            if (confirmInput) {
                confirmInput.addEventListener('input', () => {
                    const val = confirmInput.value;
                    const exactMatch = val === 'DELETE';
                    deleteBtn.disabled = !exactMatch || isBusy;
                    if (confirmHint) {
                        confirmHint.classList.remove('is-valid', 'is-invalid');
                        if (val === '') {
                            confirmHint.textContent = 'Must match DELETE exactly with no extra spaces.';
                        } else if (exactMatch) {
                            confirmHint.textContent = 'Confirmation matched. You may now delete permanently.';
                            confirmHint.classList.add('is-valid');
                        } else {
                            confirmHint.textContent = 'Incorrect text. Type DELETE in all uppercase with no spaces.';
                            confirmHint.classList.add('is-invalid');
                        }
                    }
                });
            }

            deleteBtn.addEventListener('click', async () => {
                if (isBusy) return;
                clearError();
                const typed = confirmInput ? confirmInput.value : '';
                if (typed !== 'DELETE') {
                    showError('You must type DELETE exactly (all uppercase, no spaces) to proceed.');
                    return;
                }
                if (!verificationToken) {
                    showError('Password verification is required before deleting.');
                    setStep(2);
                    return;
                }

                isBusy = true;
                deleteBtn.disabled = true;
                deleteBtn.innerHTML = '<i class="fas fa-spinner fa-spin" aria-hidden="true"></i> Deleting...';

                try {
                    const res = await fetch(deleteUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        cache: 'no-store',
                        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                        body: JSON.stringify({
                            verificationToken,
                            confirmationText: typed,
                        }),
                    });
                    const data = await res.json().catch(() => ({}));

                    if (!res.ok || !data.success) {
                        showError(data.message || `Failed to delete ${typeLabel.toLowerCase()}.`);
                        deleteBtn.disabled = false;
                        deleteBtn.textContent = 'Delete Permanently';
                        return;
                    }

                    cleanup();
                    if (typeof options.onSuccess === 'function') {
                        await options.onSuccess(data);
                    }
                    resolve({ deleted: true, data });
                } catch {
                    showError('Network error while deleting record. Please try again.');
                    deleteBtn.disabled = false;
                    deleteBtn.textContent = 'Delete Permanently';
                } finally {
                    isBusy = false;
                }
            });
        });
    }

    global.HighRiskDeleteModal = { open };
})(window);
