<?php

namespace App\Services;

use App\Models\AlumniModel;
use App\Models\UserAccountModel;
use CodeIgniter\Email\Email as EmailService;
use Config\Email as EmailConfig;

/**
 * Handles transactional authentication emails (OTP verification and password reset),
 * including resolving the sending account's display name from the configured `.env`
 * mail/SMTP account (`user_accounts`, `alumni`, or formatted from the email address).
 */
class AuthEmailService
{
    private const DEFAULT_FROM_EMAIL = 'noreply@alumni-tracer.edu.ph';
    private const DEFAULT_FROM_NAME  = 'Alumni Tracer Portal';

    /**
     * Institutional acronyms capitalized when formatting a display name from a lowercased email address.
     *
     * @var array<string, string>
     */
    private const EMAIL_ACRONYMS = [
        'ustp' => 'USTP',
        'citc' => 'CITC',
        'bsit' => 'BSIT',
        'bscs' => 'BSCS',
        'bsis' => 'BSIS',
        'coe'  => 'COE',
        'csm'  => 'CSM',
        'cea'  => 'CEA',
        'cot'  => 'COT',
        'cste' => 'CSTE',
        'ict'  => 'ICT',
        'hr'   => 'HR',
    ];

    /**
     * Generic system email handles that should not be formatted into a person's name.
     *
     * @var array<string, true>
     */
    private const GENERIC_LOCAL_PARTS = [
        'noreply'       => true,
        'donotreply'    => true,
        'noresponse'    => true,
        'mailer'        => true,
        'mailerdaemon'  => true,
        'postmaster'    => true,
        'bounce'        => true,
        'bounces'       => true,
        'notifications' => true,
        'notification'  => true,
        'automailer'    => true,
        'root'          => true,
    ];

    private UserAccountModel $userAccounts;
    private AlumniModel $alumniModel;
    private ?EmailConfig $emailConfig;
    private ?EmailService $emailServiceOverride;

    public function __construct(
        ?UserAccountModel $userAccounts = null,
        ?AlumniModel $alumniModel = null,
        ?EmailConfig $emailConfig = null,
        ?EmailService $emailServiceOverride = null
    ) {
        $this->userAccounts = $userAccounts ?? new UserAccountModel();
        $this->alumniModel = $alumniModel ?? new AlumniModel();
        $this->emailConfig = $emailConfig;
        $this->emailServiceOverride = $emailServiceOverride;
    }

    /**
     * Resolve the sender email and display name from the configured `.env` email/SMTP account.
     *
     * Priority for sender name:
     *  1. Matching account in `user_accounts` (using `fromEmail`, then `SMTPUser`)
     *  2. Matching record in `alumni` (using `fromEmail`, then `SMTPUser`)
     *  3. Human-readable name formatted from the configured sending email address
     *  4. Configured `email.fromName` or fallback "Alumni Tracer Portal"
     *
     * @return array{email: string, name: string, source: string}
     */
    public function resolveSenderIdentity(?EmailConfig $emailConfig = null): array
    {
        $config = $emailConfig ?? $this->emailConfig ?? config('Email');

        $configuredFromEmail = strtolower(trim((string) ($config->fromEmail ?? '')));
        $configuredSmtpUser  = strtolower(trim((string) ($config->SMTPUser ?? '')));

        $candidateEmails = [];
        if ($configuredFromEmail !== '' && filter_var($configuredFromEmail, FILTER_VALIDATE_EMAIL)) {
            $candidateEmails[] = $configuredFromEmail;
        }
        if ($configuredSmtpUser !== '' && filter_var($configuredSmtpUser, FILTER_VALIDATE_EMAIL)) {
            if (! in_array($configuredSmtpUser, $candidateEmails, true)) {
                $candidateEmails[] = $configuredSmtpUser;
            }
        }

        $fromEmail = $candidateEmails[0] ?? self::DEFAULT_FROM_EMAIL;

        // 1 & 2. Look up sender account name in user_accounts, then alumni
        foreach ($candidateEmails as $candidateEmail) {
            $accountName = $this->lookupAccountNameInUserAccounts($candidateEmail);
            if ($accountName !== '') {
                return [
                    'email'  => $fromEmail,
                    'name'   => $accountName,
                    'source' => 'user_accounts',
                ];
            }

            $alumniName = $this->lookupAccountNameInAlumni($candidateEmail);
            if ($alumniName !== '') {
                return [
                    'email'  => $fromEmail,
                    'name'   => $alumniName,
                    'source' => 'alumni',
                ];
            }
        }

        // 3. Format a clean display name from the configured sending email address
        foreach ($candidateEmails as $candidateEmail) {
            $derivedName = $this->formatNameFromEmail($candidateEmail);
            if ($derivedName !== '') {
                return [
                    'email'  => $fromEmail,
                    'name'   => $derivedName,
                    'source' => 'email_address',
                ];
            }
        }

        // 4. Fallback to configured email.fromName or portal default
        $configuredFromName = $this->sanitizeHeaderValue((string) ($config->fromName ?? ''));
        if ($configuredFromName !== '') {
            return [
                'email'  => $fromEmail,
                'name'   => $configuredFromName,
                'source' => 'config_fallback',
            ];
        }

        return [
            'email'  => $fromEmail,
            'name'   => self::DEFAULT_FROM_NAME,
            'source' => 'default_fallback',
        ];
    }

    /**
     * Resolve a display name for any account email (`user_accounts` -> `alumni` -> Supabase `user_metadata`).
     *
     * @param array<string, mixed>|null $userAccountRow
     * @param array<string, mixed>|null $supabaseUser
     */
    public function resolveAccountDisplayName(
        string $email,
        ?array $userAccountRow = null,
        ?array $supabaseUser = null
    ): string {
        if (is_array($userAccountRow)) {
            $name = $this->formatUserAccountRow($userAccountRow);
            if ($name !== '') {
                return $name;
            }
        }

        $normalizedEmail = strtolower(trim($email));
        if ($normalizedEmail !== '' && filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL)) {
            if ($userAccountRow === null) {
                $accountName = $this->lookupAccountNameInUserAccounts($normalizedEmail);
                if ($accountName !== '') {
                    return $accountName;
                }
            }

            $alumniName = $this->lookupAccountNameInAlumni($normalizedEmail);
            if ($alumniName !== '') {
                return $alumniName;
            }
        }

        if (is_array($supabaseUser)) {
            $metaName = $this->formatSupabaseUserMetadata($supabaseUser);
            if ($metaName !== '') {
                return $metaName;
            }
        }

        return '';
    }

    /**
     * Derive a clean display name from an email's local part (e.g. `juan.dela_cruz@ustp.edu.ph` -> `Juan Dela Cruz`).
     * Returns an empty string for invalid emails or generic `noreply`-style handles.
     */
    public function formatNameFromEmail(string $email): string
    {
        $normalized = trim($email);
        if ($normalized === '' || ! filter_var($normalized, FILTER_VALIDATE_EMAIL)) {
            return '';
        }

        $atPos = strpos($normalized, '@');
        if ($atPos === false || $atPos === 0) {
            return '';
        }

        $localPart = substr($normalized, 0, $atPos);
        $plusPos = strpos($localPart, '+');
        if ($plusPos !== false) {
            $localPart = substr($localPart, 0, $plusPos);
        }

        $compact = strtolower(preg_replace('/[^a-z0-9]/i', '', $localPart) ?? '');
        if ($compact === '' || isset(self::GENERIC_LOCAL_PARTS[$compact])) {
            return '';
        }

        // Split separators and camelCase boundaries
        $spaced = preg_replace('/[._\-]+/', ' ', $localPart) ?? $localPart;
        $spaced = preg_replace('/([a-z])([A-Z])/u', '$1 $2', $spaced) ?? $spaced;
        $spaced = TextStandardizer::collapseSpaces($spaced);
        if ($spaced === '') {
            return '';
        }

        // Preserve known institutional acronyms (e.g., `ustp` -> `USTP`) since email addresses are lowercased
        $tokens = array_map(
            static function (string $word): string {
                $lower = strtolower($word);

                return self::EMAIL_ACRONYMS[$lower] ?? $word;
            },
            explode(' ', $spaced)
        );
        $spaced = implode(' ', $tokens);

        return $this->sanitizeHeaderValue(TextStandardizer::toTitleCase($spaced, true));
    }

    /**
     * Sanitize a string for safe inclusion in email headers (`From` display name, `Subject`).
     * Prevents CRLF header injection and strips angle brackets/quotes.
     */
    public function sanitizeHeaderValue(string $value): string
    {
        $clean = preg_replace('/[\r\n\x00-\x1F\x7F<>"]+/', ' ', $value) ?? $value;
        $clean = TextStandardizer::collapseSpaces($clean);
        if (mb_strlen($clean, 'UTF-8') > 120) {
            $clean = rtrim(mb_substr($clean, 0, 120, 'UTF-8'));
        }

        return $clean;
    }

    /**
     * Build the customized password reset email payload (sender display name, subject, greeting, HTML, and plain text).
     *
     * @param array<string, mixed>|null $recipientAccount
     * @param array<string, mixed>|null $supabaseUser
     * @return array{
     *     from_email: string,
     *     from_name: string,
     *     sender_source: string,
     *     to_email: string,
     *     recipient_name: string,
     *     subject: string,
     *     html: string,
     *     text: string
     * }
     */
    public function buildPasswordResetEmail(
        string $recipientEmail,
        string $actionLink,
        ?array $recipientAccount = null,
        ?array $supabaseUser = null,
        ?EmailConfig $emailConfig = null
    ): array {
        $sender = $this->resolveSenderIdentity($emailConfig);
        $fromEmail = $sender['email'];
        $fromName = $sender['name'];

        $toEmail = strtolower(trim($recipientEmail));
        $recipientName = $this->resolveAccountDisplayName($toEmail, $recipientAccount, $supabaseUser);

        $subject = $this->sanitizeHeaderValue("{$fromName} - Password Reset Request");

        $safeSenderName = $this->escapeHtml($fromName);
        $safeRecipientName = $this->escapeHtml($recipientName);
        $safeActionLink = $this->escapeHtml($actionLink);
        $year = date('Y');

        $greetingHtml = $safeRecipientName !== '' ? "Hello {$safeRecipientName}," : 'Hello,';
        $greetingText = $recipientName !== '' ? "Hello {$recipientName}," : 'Hello,';

        $htmlMessage = '
            <div style="max-width: 560px; margin: 0 auto; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, Helvetica, Arial, sans-serif; background: #ffffff; border-radius: 12px; overflow: hidden; border: 1px solid #e2e8f0; box-shadow: 0 4px 12px rgba(0,0,0,0.06);">
                <div style="background: linear-gradient(135deg, #2563eb 0%, #1e40af 100%); padding: 28px 24px; text-align: center; color: #ffffff;">
                    <h1 style="margin: 0; font-size: 22px; font-weight: 700; letter-spacing: -0.3px;">' . $safeSenderName . '</h1>
                    <p style="margin: 6px 0 0; font-size: 14px; opacity: 0.88;">Alumni Tracer Portal &middot; Password Reset</p>
                </div>
                <div style="padding: 32px 24px; color: #1e293b;">
                    <p style="font-size: 15px; line-height: 1.6; margin: 0 0 16px;">' . $greetingHtml . '</p>
                    <p style="font-size: 15px; line-height: 1.6; margin: 0 0 24px;">Greetings from <strong>' . $safeSenderName . '</strong> (Alumni Tracer Portal). We received a request to reset the password for your account. Click the button below to create a new password:</p>
                    <div style="text-align: center; margin: 0 0 24px;">
                        <a href="' . $safeActionLink . '" style="display: inline-block; background: linear-gradient(135deg, #2563eb 0%, #1e40af 100%); color: #ffffff; text-decoration: none; font-weight: 700; font-size: 15px; padding: 14px 28px; border-radius: 10px;">Reset Password</a>
                    </div>
                    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 16px; margin: 0 0 20px;">
                        <p style="font-size: 12px; color: #64748b; margin: 0 0 6px;">If the button above does not work, copy and paste this link into your browser:</p>
                        <p style="font-size: 12px; word-break: break-all; margin: 0;"><a href="' . $safeActionLink . '" style="color: #1d4ed8; text-decoration: underline;">' . $safeActionLink . '</a></p>
                    </div>
                    <p style="font-size: 13px; color: #64748b; line-height: 1.5; margin: 0 0 20px;">This password reset link is single-use and expires shortly. If you did not request a password reset, you can safely ignore this email and your password will remain unchanged.</p>
                    <p style="font-size: 14px; color: #334155; line-height: 1.6; margin: 0;">Best regards,<br><strong>' . $safeSenderName . '</strong><br><span style="font-size: 12.5px; color: #64748b;">Alumni Tracer Portal</span></p>
                </div>
                <div style="background: #f8fafc; padding: 16px 24px; border-top: 1px solid #e2e8f0; text-align: center; font-size: 12px; color: #94a3b8;">
                    &copy; ' . $year . ' ' . $safeSenderName . ' &middot; Alumni Tracer Portal. All rights reserved.
                </div>
            </div>';

        $plainTextMessage = implode("\n", [
            $greetingText,
            '',
            "Greetings from {$fromName} (Alumni Tracer Portal).",
            'We received a request to reset the password for your account.',
            '',
            'Reset your password using the link below:',
            $actionLink,
            '',
            'This password reset link is single-use and expires shortly. If you did not request a password reset, you can safely ignore this email and your password will remain unchanged.',
            '',
            'Best regards,',
            $fromName,
            'Alumni Tracer Portal',
        ]);

        return [
            'from_email'     => $fromEmail,
            'from_name'      => $fromName,
            'sender_source'  => $sender['source'],
            'to_email'       => $toEmail,
            'recipient_name' => $recipientName,
            'subject'        => $subject,
            'html'           => $htmlMessage,
            'text'           => $plainTextMessage,
        ];
    }

    /**
     * Build and send a customized password reset email via Brevo API -> Resend API -> CodeIgniter SMTP.
     *
     * @param array<string, mixed>|null $recipientAccount
     * @param array<string, mixed>|null $supabaseUser
     * @return array{
     *     sent: bool,
     *     from_email: string,
     *     from_name: string,
     *     sender_source: string,
     *     recipient_name: string,
     *     subject: string
     * }
     */
    public function sendPasswordResetEmail(
        string $recipientEmail,
        string $actionLink,
        ?array $recipientAccount = null,
        ?array $supabaseUser = null,
        ?EmailConfig $emailConfig = null
    ): array {
        $built = $this->buildPasswordResetEmail(
            $recipientEmail,
            $actionLink,
            $recipientAccount,
            $supabaseUser,
            $emailConfig
        );

        $sent = false;
        if (
            $built['to_email'] !== ''
            && filter_var($built['to_email'], FILTER_VALIDATE_EMAIL)
            && preg_match('/^https?:\/\//i', trim($actionLink)) === 1
        ) {
            $sent = $this->sendEmail(
                $built['from_email'],
                $built['from_name'],
                $built['to_email'],
                $built['subject'],
                $built['html'],
                $built['text'],
                $emailConfig
            );
        }

        return [
            'sent'           => $sent,
            'from_email'     => $built['from_email'],
            'from_name'      => $built['from_name'],
            'sender_source'  => $built['sender_source'],
            'recipient_name' => $built['recipient_name'],
            'subject'        => $built['subject'],
        ];
    }

    /**
     * Deliver a transactional email via HTTPS Email APIs (Brevo, then Resend) with fallback to CodeIgniter SMTP.
     */
    public function sendEmail(
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $subject,
        string $htmlMessage,
        string $plainTextMessage = '',
        ?EmailConfig $emailConfig = null
    ): bool {
        $config = $emailConfig ?? $this->emailConfig ?? config('Email');

        $cleanFromEmail = strtolower(trim($fromEmail));
        if ($cleanFromEmail === '' || ! filter_var($cleanFromEmail, FILTER_VALIDATE_EMAIL)) {
            $cleanFromEmail = self::DEFAULT_FROM_EMAIL;
        }

        $cleanFromName = $this->sanitizeHeaderValue($fromName);
        if ($cleanFromName === '') {
            $cleanFromName = self::DEFAULT_FROM_NAME;
        }

        $cleanToEmail = strtolower(trim($toEmail));
        if ($cleanToEmail === '' || ! filter_var($cleanToEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $cleanSubject = $this->sanitizeHeaderValue($subject);

        $mailSent = false;
        try {
            if ($this->emailServiceOverride === null) {
                // 1. Prefer HTTPS Email APIs (Brevo, then Resend) — works on hosts where SMTP ports are blocked
                $brevoKey = trim((string) (env('BREVO_API_KEY') ?? env('email_brevoApiKey') ?? env('email.brevoApiKey') ?? ''));
                $resendKey = trim((string) (env('RESEND_API_KEY') ?? env('email_resendApiKey') ?? env('email.resendApiKey') ?? ''));

                if ($brevoKey !== '') {
                    $mailSent = $this->sendEmailViaBrevoApi(
                        $brevoKey,
                        $cleanFromEmail,
                        $cleanFromName,
                        $cleanToEmail,
                        $cleanSubject,
                        $htmlMessage,
                        $plainTextMessage
                    );
                }
                if (! $mailSent && $resendKey !== '') {
                    $mailSent = $this->sendEmailViaResendApi(
                        $resendKey,
                        $cleanFromEmail,
                        $cleanFromName,
                        $cleanToEmail,
                        $cleanSubject,
                        $htmlMessage,
                        $plainTextMessage
                    );
                }
            }

            // 2. Fallback to CodeIgniter SMTP (e.g., local XAMPP or hosts with outbound SMTP enabled)
            if (! $mailSent) {
                $emailService = $this->emailServiceOverride ?? \Config\Services::email($config, false);
                $emailService->clear(true);
                $emailService->setMailType('html');
                $emailService->setFrom($cleanFromEmail, $cleanFromName);
                $emailService->setTo($cleanToEmail);
                $emailService->setSubject($cleanSubject);
                $emailService->setMessage($htmlMessage);
                if ($plainTextMessage !== '') {
                    $emailService->setAltMessage($plainTextMessage);
                }

                $mailSent = (bool) $emailService->send(false);
                if (! $mailSent) {
                    log_message('error', 'Email Delivery Failed: ' . $emailService->printDebugger(['headers']));
                }
            }
        } catch (\Throwable $e) {
            log_message('error', 'Email Send Error: ' . $e->getMessage());
            $mailSent = false;
        }

        return $mailSent;
    }

    /**
     * Send transactional email over HTTPS via Brevo API v3.
     */
    private function sendEmailViaBrevoApi(
        string $apiKey,
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $subject,
        string $htmlContent,
        string $textContent = ''
    ): bool {
        try {
            $body = [
                'sender'      => ['name' => $fromName, 'email' => $fromEmail],
                'to'          => [['email' => $toEmail]],
                'subject'     => $subject,
                'htmlContent' => $htmlContent,
            ];
            if ($textContent !== '') {
                $body['textContent'] = $textContent;
            }

            $payload = json_encode($body);

            $ch = curl_init('https://api.brevo.com/v3/smtp/email');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_HTTPHEADER     => [
                    'accept: application/json',
                    'content-type: application/json',
                    'api-key: ' . $apiKey,
                ],
                CURLOPT_POSTFIELDS     => $payload,
            ]);
            $responseBody = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($curlErr !== '' || $httpCode < 200 || $httpCode >= 300) {
                log_message('error', "Brevo API Delivery Failed (HTTP {$httpCode}): {$curlErr} {$responseBody}");
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            log_message('error', 'Brevo API Error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send transactional email over HTTPS via Resend API.
     */
    private function sendEmailViaResendApi(
        string $apiKey,
        string $fromEmail,
        string $fromName,
        string $toEmail,
        string $subject,
        string $htmlContent,
        string $textContent = ''
    ): bool {
        try {
            $body = [
                'from'    => "{$fromName} <{$fromEmail}>",
                'to'      => [$toEmail],
                'subject' => $subject,
                'html'    => $htmlContent,
            ];
            if ($textContent !== '') {
                $body['text'] = $textContent;
            }

            $payload = json_encode($body);

            $ch = curl_init('https://api.resend.com/emails');
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/json',
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $apiKey,
                ],
                CURLOPT_POSTFIELDS     => $payload,
            ]);
            $responseBody = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($curlErr !== '' || $httpCode < 200 || $httpCode >= 300) {
                log_message('error', "Resend API Delivery Failed (HTTP {$httpCode}): {$curlErr} {$responseBody}");
                return false;
            }

            return true;
        } catch (\Throwable $e) {
            log_message('error', 'Resend API Error: ' . $e->getMessage());
            return false;
        }
    }

    private function lookupAccountNameInUserAccounts(string $email): string
    {
        try {
            $row = $this->userAccounts->findByEmail($email);
            if (is_array($row)) {
                return $this->formatUserAccountRow($row);
            }
        } catch (\Throwable $e) {
            log_message('debug', 'AuthEmailService::lookupAccountNameInUserAccounts notice: {msg}', ['msg' => $e->getMessage()]);
        }

        return '';
    }

    private function lookupAccountNameInAlumni(string $email): string
    {
        try {
            $row = $this->alumniModel->findByEmail($email);
            if (is_array($row)) {
                return $this->formatAlumniRow($row);
            }
        } catch (\Throwable $e) {
            log_message('debug', 'AuthEmailService::lookupAccountNameInAlumni notice: {msg}', ['msg' => $e->getMessage()]);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function formatUserAccountRow(array $row): string
    {
        $first = TextStandardizer::toPersonTitleCase((string) ($row['First_Name'] ?? $row['first_name'] ?? ''));
        $rawLast = (string) ($row['Last_Name'] ?? $row['last_name'] ?? '');
        $role = strtolower(trim((string) ($row['Role'] ?? $row['role'] ?? '')));
        $last = $role === 'alumni'
            ? TextStandardizer::toAlumniSurname($rawLast)
            : TextStandardizer::toPersonTitleCase($rawLast);

        $base = trim($first . ' ' . $last);
        $suffix = TextStandardizer::formatSuffix((string) ($row['Suffix'] ?? $row['suffix'] ?? '')) ?? '';
        if ($suffix !== '' && strcasecmp($suffix, 'none') !== 0) {
            if ($base === '') {
                $base = $suffix;
            } elseif (! preg_match('/\s+' . preg_quote($suffix, '/') . '$/i', $base)) {
                $base .= ' ' . $suffix;
            }
        }

        return $this->sanitizeHeaderValue($base);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function formatAlumniRow(array $row): string
    {
        $fullName = AlumniModel::formatFullName(
            (string) ($row['FirstName'] ?? ''),
            (string) ($row['LastName'] ?? ''),
            isset($row['suffix']) ? (string) $row['suffix'] : null
        );

        return $this->sanitizeHeaderValue($fullName);
    }

    /**
     * @param array<string, mixed> $supabaseUser
     */
    private function formatSupabaseUserMetadata(array $supabaseUser): string
    {
        $userMeta = is_array($supabaseUser['user_metadata'] ?? null) ? $supabaseUser['user_metadata'] : [];
        if ($userMeta === []) {
            return '';
        }

        $appMeta = is_array($supabaseUser['app_metadata'] ?? null) ? $supabaseUser['app_metadata'] : [];
        $role = strtolower(trim((string) ($appMeta['role'] ?? '')));

        $first = TextStandardizer::toPersonTitleCase((string) ($userMeta['first_name'] ?? ''));
        $rawLast = (string) ($userMeta['last_name'] ?? '');
        $last = $role === 'alumni'
            ? TextStandardizer::toAlumniSurname($rawLast)
            : TextStandardizer::toPersonTitleCase($rawLast);

        $combined = trim($first . ' ' . $last);
        if ($combined !== '') {
            return $this->sanitizeHeaderValue($combined);
        }

        $fullName = trim((string) ($userMeta['full_name'] ?? $userMeta['name'] ?? ''));
        if ($fullName !== '') {
            return $this->sanitizeHeaderValue(TextStandardizer::toPersonTitleCase($fullName));
        }

        return '';
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
