<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="<?= esc(csrf_hash()) ?>">
  <title>USTP Alumni Tracer - Portal Login & Registration</title>
  <link rel="icon" type="image/jpeg" href="<?= base_url('images/ustp-alumni-logo.jpg') ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= base_url('CSS/Main.css') ?>?v=<?= @filemtime(FCPATH . 'CSS/Main.css') ?: '20261220' ?>">
</head>
<body>
  <!-- Ambient background lighting effects -->
  <div class="bg-ambient-orb bg-orb-1"></div>
  <div class="bg-ambient-orb bg-orb-2"></div>

  <div class="auth-page-wrapper">
    <div class="container">
      
      <!-- Minimalist Card Header -->
      <div class="auth-card-header">
        <div class="brand-logo-wrap">
          <img src="<?= base_url('images/ustp-alumni-logo.jpg') ?>" alt="USTP Alumni Association Logo" class="brand-logo-img">
        </div>
        <div class="brand-title">USTP Alumni Tracer</div>
        <h2 id="authHeading" class="auth-heading">Welcome Back</h2>
        <p id="authSubheading" class="auth-subheading">Please enter your credentials to access your account</p>
      </div>

      <!-- Modern Tabs -->
      <div class="tabs" role="tablist" aria-label="Authentication options">
        <button type="button" class="tab-btn active" data-target="loginForm" role="tab" id="tabLogin" aria-selected="true" aria-controls="loginForm">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/>
            <polyline points="10 17 15 12 10 7"/>
            <line x1="15" y1="12" x2="3" y2="12"/>
          </svg>
          Sign In
        </button>
        <button type="button" class="tab-btn" data-target="signupForm" role="tab" id="tabSignup" aria-selected="false" aria-controls="signupForm">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
            <circle cx="8.5" cy="7" r="4"/>
            <line x1="20" y1="8" x2="20" y2="14"/>
            <line x1="23" y1="11" x2="17" y2="11"/>
          </svg>
          Register
        </button>
      </div>

      <div class="forms-container">

        <!-- Login Form -->
        <div class="form active" id="loginForm" role="tabpanel" aria-labelledby="tabLogin">
          <div id="loginAlert" class="alert" role="alert" aria-live="polite"></div>

          <form id="loginInnerForm" novalidate>
            <div class="form-group">
              <label for="loginIdentifier">Email or Account ID</label>
              <div class="input-with-icon">
                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
                  <circle cx="12" cy="7" r="4"/>
                </svg>
                <input type="text" id="loginIdentifier" name="identifier" placeholder="e.g. alumni@example.com or ALUMNI001" autocomplete="username" required>
              </div>
            </div>

            <div class="form-group">
              <label for="loginPassword">Password</label>
              <div class="input-with-icon">
                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                  <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                </svg>
                <input type="password" id="loginPassword" name="password" placeholder="Enter your password" autocomplete="current-password" required>
                <button type="button" class="password-toggle-btn" id="toggleLoginPasswordBtn" aria-label="Toggle password visibility">
                  <svg id="pwdEyeIcon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                </button>
              </div>
            </div>

            <div style="text-align:right;margin:-6px 0 14px;">
              <a href="#" id="openForgotPasswordLink" style="font-size:12.5px;color:#1d4ed8;text-decoration:none;font-weight:600;">Forgot password?</a>
            </div>

            <button class="btn-login" id="loginBtn" type="submit">
              <span>Sign In to Account</span>
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="5" y1="12" x2="19" y2="12"/>
                <polyline points="12 5 19 12 12 19"/>
              </svg>
            </button>
          </form>

          <div class="footer-links">
            <a href="#" id="openSignupLink">Need an alumni account? <strong>Register now</strong></a>
          </div>
        </div>

        <!-- Forgot Password Form -->
        <div class="form" id="forgotPasswordForm" role="tabpanel" aria-label="Forgot Password">
          <div id="forgotAlert" class="alert" role="alert" aria-live="polite"></div>
          <p style="font-size:13.5px;color:#475569;margin:0 0 16px;line-height:1.5;">
            Enter your registered email address and we'll send you a password reset link.
          </p>
          <div class="form-group">
            <label for="forgotEmail">Email Address</label>
            <input type="email" id="forgotEmail" placeholder="name@ustp.edu.ph" autocomplete="email">
          </div>
          <button class="btn-login" id="forgotPasswordBtn" type="button">
            <span>Send Reset Link</span>
          </button>
          <div class="footer-links">
            <a href="#" id="backFromForgotLink">Remembered your password? <strong>Sign in</strong></a>
          </div>
        </div>

        <!-- Reset Password Form (shown when returning via Supabase recovery link) -->
        <div class="form" id="resetPasswordForm" role="tabpanel" aria-label="Reset Password">
          <div id="resetAlert" class="alert" role="alert" aria-live="polite"></div>
          <p style="font-size:13.5px;color:#475569;margin:0 0 16px;line-height:1.5;">
            Create a new password for your account (at least 8 characters, 1 uppercase letter, 1 number).
          </p>
          <div class="form-group">
            <label for="resetNewPassword">New Password</label>
            <input type="password" id="resetNewPassword" placeholder="Enter new password" autocomplete="new-password">
          </div>
          <div class="form-group">
            <label for="resetConfirmPassword">Confirm New Password</label>
            <input type="password" id="resetConfirmPassword" placeholder="Confirm new password" autocomplete="new-password">
          </div>
          <button class="btn-login" id="resetPasswordBtn" type="button">
            <span>Update Password</span>
          </button>
          <div class="footer-links">
            <a href="#" id="backFromResetLink">Back to <strong>Sign in</strong></a>
          </div>
        </div>

        <!-- Sign Up Form (Multi-step Wizard) -->
        <div class="form" id="signupForm" role="tabpanel" aria-labelledby="tabSignup">
          <div id="signupAlert" class="alert" role="alert" aria-live="polite"></div>
          <div id="signupProgress" class="signup-progress"></div>
          <div id="signupSteps"></div>

          <div class="footer-links">
            <a href="#" id="backToLoginLink">Already have an account? <strong>Sign in</strong></a>
          </div>
        </div>


      </div>
    </div>
  </div>

  <!-- Alumni Profile Completion Modal (shown after login only if required personal/emergency info is missing) -->
  <div id="alumniProfileCompletionModal" class="profile-complete-modal" role="dialog" aria-modal="true" aria-labelledby="profileCompleteTitle" hidden>
    <div class="profile-complete-dialog">
      <div class="profile-complete-header">
        <div class="profile-complete-header-top">
          <div class="profile-complete-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
              <circle cx="8.5" cy="7" r="4"/>
              <polyline points="17 11 19 13 23 9"/>
            </svg>
          </div>
          <div>
            <div class="profile-complete-badge">One-Time Profile Setup</div>
            <h3 id="profileCompleteTitle">Complete Your Personal Information</h3>
          </div>
        </div>
        <p>Please fill in your personal and emergency contact details below to finish signing in to your Alumni Portal.</p>
      </div>
      <div class="profile-complete-body">
        <div class="alert" id="profileCompleteAlert" style="display:none;"></div>
        <form id="alumniProfileCompletionForm" novalidate>
          <div class="profile-complete-section">
            <div class="profile-complete-section-label">Personal Details <span class="req-star">*</span></div>
            <div class="profile-complete-row">
              <div class="form-group">
                <label for="completeSex">Sex</label>
                <select id="completeSex" name="sex" required>
                  <option value="">Select Sex</option>
                  <option value="Male">Male</option>
                  <option value="Female">Female</option>
                </select>
              </div>
            </div>

            <div class="profile-complete-dob-grid">
              <div class="form-group">
                <label for="completeBirthMonth">Birth Month</label>
                <select id="completeBirthMonth" name="birth_month" required>
                  <option value="">Month</option>
                  <option value="1">January</option>
                  <option value="2">February</option>
                  <option value="3">March</option>
                  <option value="4">April</option>
                  <option value="5">May</option>
                  <option value="6">June</option>
                  <option value="7">July</option>
                  <option value="8">August</option>
                  <option value="9">September</option>
                  <option value="10">October</option>
                  <option value="11">November</option>
                  <option value="12">December</option>
                </select>
              </div>
              <div class="form-group">
                <label for="completeBirthDate">Birth Date</label>
                <select id="completeBirthDate" name="birth_date" required>
                  <option value="">Day</option>
                </select>
              </div>
              <div class="form-group">
                <label for="completeBirthYear">Birth Year</label>
                <select id="completeBirthYear" name="birth_year" required>
                  <option value="">Year</option>
                </select>
              </div>
            </div>
          </div>

          <div class="profile-complete-section">
            <div class="profile-complete-section-label">Emergency Contact <span class="req-star">*</span></div>
            <div class="profile-complete-row-2">
              <div class="form-group">
                <label for="completeEmergencyName">Contact Person Name</label>
                <input type="text" id="completeEmergencyName" name="emergency_contact_name" placeholder="e.g. Maria Dela Cruz" maxlength="30" required>
              </div>
              <div class="form-group">
                <label for="completeEmergencyContact">Contact Number</label>
                <input type="tel" id="completeEmergencyContact" name="emergency_contact" placeholder="09171234567" maxlength="11" inputmode="numeric" pattern="09[0-9]{9}" autocomplete="tel-national" required>
              </div>
            </div>
          </div>

          <div class="profile-complete-actions">
            <button type="submit" class="btn-login profile-complete-submit-btn" id="saveProfileCompletionBtn">
              Save &amp; Continue to Portal
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <!-- Mandatory First-Login New Password Modal (Head Admin & Coordinator) -->
  <div id="firstLoginPasswordModal" class="profile-complete-modal" role="dialog" aria-modal="true" aria-labelledby="firstLoginPwdTitle" hidden>
    <div class="profile-complete-dialog" style="width:min(480px, calc(100vw - 32px));">
      <div class="profile-complete-header">
        <div class="profile-complete-header-top">
          <div class="profile-complete-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
              <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
            </svg>
          </div>
          <div>
            <div class="profile-complete-badge">First-Time Sign In &middot; Security Setup</div>
            <h3 id="firstLoginPwdTitle">Create Your New Password</h3>
          </div>
        </div>
        <p id="firstLoginPwdSubtitle">Welcome! Please replace your temporary password with a personal password before accessing your portal.</p>
      </div>
      <div class="profile-complete-body">
        <div class="alert" id="firstLoginPwdAlert" role="alert" aria-live="polite" style="display:none;"></div>
        <form id="firstLoginPasswordForm" novalidate>
          <div class="profile-complete-section">
            <div class="profile-complete-section-label">Set New Password <span class="req-star">*</span></div>
            <div class="form-group">
              <label for="firstLoginNewPassword">New Password</label>
              <div class="input-with-icon">
                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
                  <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                </svg>
                <input type="password" id="firstLoginNewPassword" name="new_password" placeholder="Enter your new password" autocomplete="new-password" required>
                <button type="button" class="password-toggle-btn" id="toggleFirstLoginNewPwdBtn" aria-label="Toggle new password visibility">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                </button>
              </div>
            </div>

            <div class="form-group">
              <label for="firstLoginConfirmPassword">Confirm New Password</label>
              <div class="input-with-icon">
                <svg class="input-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                  <polyline points="20 6 9 17 4 12"/>
                </svg>
                <input type="password" id="firstLoginConfirmPassword" name="confirm_password" placeholder="Re-enter your new password" autocomplete="new-password" required>
                <button type="button" class="password-toggle-btn" id="toggleFirstLoginConfirmPwdBtn" aria-label="Toggle confirm password visibility">
                  <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/>
                    <circle cx="12" cy="12" r="3"/>
                  </svg>
                </button>
              </div>
            </div>

            <div class="flp-rules" aria-live="polite">
              <span class="flp-rule" id="flpRuleLen">8+ characters</span>
              <span class="flp-rule" id="flpRuleUpper">1 uppercase letter</span>
              <span class="flp-rule" id="flpRuleNum">1 number</span>
              <span class="flp-rule" id="flpRuleMatch">Passwords match</span>
            </div>
          </div>

          <div class="flp-actions">
            <button type="button" class="flp-signout-btn" id="firstLoginSignOutBtn">Sign Out</button>
            <button type="submit" class="btn-login profile-complete-submit-btn" id="saveFirstLoginPasswordBtn">
              Save Password &amp; Continue
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <script>
    window.appBaseUrl = <?= json_encode(base_url('/'), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    window.signupOptions = <?= json_encode($signupOptions ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    window.pendingFirstLoginPasswordChange = <?= json_encode($pendingFirstLoginPasswordChange ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;


    // Password visibility toggle
    document.addEventListener('DOMContentLoaded', () => {
      const toggleBtn = document.getElementById('toggleLoginPasswordBtn');
      const pwdInput = document.getElementById('loginPassword');
      if (toggleBtn && pwdInput) {
        toggleBtn.addEventListener('click', () => {
          const isPassword = pwdInput.type === 'password';
          pwdInput.type = isPassword ? 'text' : 'password';
          toggleBtn.innerHTML = isPassword 
            ? `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>`
            : `<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>`;
        });
      }

      // Update heading dynamically on tab switch
      const tabBtns = document.querySelectorAll('.tab-btn');
      const heading = document.getElementById('authHeading');
      const subheading = document.getElementById('authSubheading');
      
      tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
          if (btn.dataset.target === 'signupForm') {
            if (heading) heading.textContent = 'Create Account';
            if (subheading) subheading.textContent = 'Join the official alumni community in 4 quick steps';
          } else {
            if (heading) heading.textContent = 'Welcome Back';
            if (subheading) subheading.textContent = 'Please enter your credentials to access your account';
          }
        });
      });

      const openSignup = document.getElementById('openSignupLink');
      const backLogin = document.getElementById('backToLoginLink');
      if (openSignup) {
        openSignup.addEventListener('click', () => {
          if (heading) heading.textContent = 'Create Account';
          if (subheading) subheading.textContent = 'Join the official alumni community in 4 quick steps';
        });
      }
      if (backLogin) {
        backLogin.addEventListener('click', () => {
          if (heading) heading.textContent = 'Welcome Back';
          if (subheading) subheading.textContent = 'Please enter your credentials to access your account';
        });
      }
    });
  </script>
  <script src="<?= base_url('JS/CsrfFetch.js') ?>?v=<?= @filemtime(FCPATH . 'JS/CsrfFetch.js') ?: '20261220' ?>"></script>
  <script src="<?= base_url('JS/ActionConfirm.js') ?>?v=<?= @filemtime(FCPATH . 'JS/ActionConfirm.js') ?: '20261220' ?>"></script>
  <script src="<?= base_url('JS/TextStandardizer.js') ?>?v=<?= @filemtime(FCPATH . 'JS/TextStandardizer.js') ?: '20261222' ?>"></script>
  <script src="<?= base_url('JS/Main.js') ?>?v=<?= @filemtime(FCPATH . 'JS/Main.js') ?: '20261220' ?>"></script>
</body>
</html>
