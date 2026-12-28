<?php

namespace Tests\Feature;

use App\Services\AuthEmailService;
use App\Services\SupabaseAuthService;
use CodeIgniter\Config\Factories;
use CodeIgniter\Email\Email as EmailService;
use Config\Email as EmailConfig;
use Config\Supabase as SupabaseConfig;
use Tests\Support\PostgresFeatureTestCase;

/**
 * Tests dynamic sender-account naming and personalized greeting for password reset emails.
 *
 * @internal
 */
final class PasswordResetEmailTest extends PostgresFeatureTestCase
{
    public function testSenderIdentityResolvesFromUserAccountsForConfiguredFromEmail(): void
    {
        $this->seedUserAccount([
            'First_Name' => 'Joshua',
            'Last_Name'  => 'Agusan',
            'Email'      => 'joshua.sender@ustp.edu.ph',
            'Role'       => 'developer',
        ]);

        $emailConfig = new EmailConfig();
        $emailConfig->fromEmail = 'joshua.sender@ustp.edu.ph';
        $emailConfig->SMTPUser  = 'joshua.sender@ustp.edu.ph';
        $emailConfig->fromName  = 'Alumni Tracer Portal';

        $service = new AuthEmailService();
        $identity = $service->resolveSenderIdentity($emailConfig);

        $this->assertSame('joshua.sender@ustp.edu.ph', $identity['email']);
        $this->assertSame('Joshua Agusan', $identity['name']);
        $this->assertSame('user_accounts', $identity['source']);
    }

    public function testSenderIdentityResolvesFromSmtpUserWhenFromEmailIsNoReply(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'elena.head@ustp.edu.ph');
        $this->seedUserAccount([
            'First_Name' => 'Elena',
            'Last_Name'  => 'Reyes',
            'Email'      => 'elena.head@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);

        $emailConfig = new EmailConfig();
        $emailConfig->fromEmail = 'noreply@ustp.edu.ph';
        $emailConfig->SMTPUser  = 'elena.head@ustp.edu.ph';
        $emailConfig->fromName  = 'Alumni Tracer Portal';

        $service = new AuthEmailService();
        $identity = $service->resolveSenderIdentity($emailConfig);

        $this->assertSame('noreply@ustp.edu.ph', $identity['email']);
        $this->assertSame('Elena Reyes', $identity['name']);
        $this->assertSame('user_accounts', $identity['source']);
    }

    public function testSenderIdentityResolvesFromAlumniTableWhenNotInUserAccounts(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.alumni@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $this->seedAlumni($collegeId, $deptId, [
            'FirstName' => 'Carlo',
            'LastName'  => 'Mendoza',
            'suffix'    => 'Jr.',
            'Email'     => 'carlo.alumni@ustp.edu.ph',
        ]);

        $emailConfig = new EmailConfig();
        $emailConfig->fromEmail = 'carlo.alumni@ustp.edu.ph';
        $emailConfig->SMTPUser  = '';
        $emailConfig->fromName  = 'Alumni Tracer Portal';

        $service = new AuthEmailService();
        $identity = $service->resolveSenderIdentity($emailConfig);

        $this->assertSame('carlo.alumni@ustp.edu.ph', $identity['email']);
        $this->assertSame('Carlo MENDOZA Jr.', $identity['name']);
        $this->assertSame('alumni', $identity['source']);
    }

    public function testSenderIdentityFormatsNameFromEmailAndHandlesNoReplyFallback(): void
    {
        $service = new AuthEmailService();

        $personalConfig = new EmailConfig();
        $personalConfig->fromEmail = 'maria.dela_cruz@gmail.com';
        $personalConfig->SMTPUser  = '';
        $personalConfig->fromName  = 'Alumni Tracer Portal';
        $personalIdentity = $service->resolveSenderIdentity($personalConfig);
        $this->assertSame('maria.dela_cruz@gmail.com', $personalIdentity['email']);
        $this->assertSame('Maria Dela Cruz', $personalIdentity['name']);
        $this->assertSame('email_address', $personalIdentity['source']);

        $acronymConfig = new EmailConfig();
        $acronymConfig->fromEmail = '';
        $acronymConfig->SMTPUser  = 'ustp.alumni-office@ustp.edu.ph';
        $acronymConfig->fromName  = 'Alumni Tracer Portal';
        $acronymIdentity = $service->resolveSenderIdentity($acronymConfig);
        $this->assertSame('ustp.alumni-office@ustp.edu.ph', $acronymIdentity['email']);
        $this->assertSame('USTP Alumni Office', $acronymIdentity['name']);
        $this->assertSame('email_address', $acronymIdentity['source']);

        $noReplyConfig = new EmailConfig();
        $noReplyConfig->fromEmail = 'no-reply@alumni-tracer.edu.ph';
        $noReplyConfig->SMTPUser  = '';
        $noReplyConfig->fromName  = 'USTP Alumni Tracer';
        $noReplyIdentity = $service->resolveSenderIdentity($noReplyConfig);
        $this->assertSame('no-reply@alumni-tracer.edu.ph', $noReplyIdentity['email']);
        $this->assertSame('USTP Alumni Tracer', $noReplyIdentity['name']);
        $this->assertSame('config_fallback', $noReplyIdentity['source']);
    }

    public function testSendPasswordResetEmailUsesSenderAccountNameAndRecipientGreeting(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'maria.recipient@ustp.edu.ph');
        $this->seedUserAccount([
            'First_Name' => 'Joshua',
            'Last_Name'  => 'Agusan',
            'Email'      => 'joshua.sender@ustp.edu.ph',
            'Role'       => 'developer',
        ]);
        $this->seedUserAccount([
            'First_Name' => 'Maria',
            'Last_Name'  => 'Santos',
            'Email'      => 'maria.recipient@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);

        $emailConfig = new EmailConfig();
        $emailConfig->fromEmail = 'joshua.sender@ustp.edu.ph';
        $emailConfig->SMTPUser  = 'joshua.sender@ustp.edu.ph';
        $emailConfig->fromName  = 'Alumni Tracer Portal';

        $recoveryLink = 'https://example.supabase.co/auth/v1/verify?token=abc123&type=recovery&redirect_to=https%3A%2F%2Fportal.ustp.edu.ph%2F';

        $capturedHtml = '';
        $capturedText = '';

        $mockEmail = $this->createMock(EmailService::class);
        $mockEmail->expects($this->once())->method('clear')->with(true)->willReturnSelf();
        $mockEmail->expects($this->once())->method('setMailType')->with('html')->willReturnSelf();
        $mockEmail->expects($this->once())->method('setFrom')->with('joshua.sender@ustp.edu.ph', 'Joshua Agusan')->willReturnSelf();
        $mockEmail->expects($this->once())->method('setTo')->with('maria.recipient@ustp.edu.ph')->willReturnSelf();
        $mockEmail->expects($this->once())->method('setSubject')->with('Joshua Agusan - Password Reset Request')->willReturnSelf();
        $mockEmail->expects($this->once())->method('setMessage')->willReturnCallback(
            static function (string $body) use (&$capturedHtml, $mockEmail): EmailService {
                $capturedHtml = $body;
                return $mockEmail;
            }
        );
        $mockEmail->expects($this->once())->method('setAltMessage')->willReturnCallback(
            static function (string $alt) use (&$capturedText, $mockEmail): EmailService {
                $capturedText = $alt;
                return $mockEmail;
            }
        );
        $mockEmail->expects($this->once())->method('send')->with(false)->willReturn(true);

        $service = new AuthEmailService(null, null, $emailConfig, $mockEmail);
        $result = $service->sendPasswordResetEmail('maria.recipient@ustp.edu.ph', $recoveryLink);

        $this->assertTrue($result['sent']);
        $this->assertSame('joshua.sender@ustp.edu.ph', $result['from_email']);
        $this->assertSame('Joshua Agusan', $result['from_name']);
        $this->assertSame('user_accounts', $result['sender_source']);
        $this->assertSame('Maria Santos', $result['recipient_name']);
        $this->assertSame('Joshua Agusan - Password Reset Request', $result['subject']);

        $this->assertStringContainsString('Hello Maria Santos,', $capturedHtml);
        $this->assertStringContainsString('Greetings from <strong>Joshua Agusan</strong>', $capturedHtml);
        $this->assertStringContainsString('Best regards,<br><strong>Joshua Agusan</strong>', $capturedHtml);
        $this->assertStringContainsString(htmlspecialchars($recoveryLink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), $capturedHtml);

        $this->assertStringContainsString('Hello Maria Santos,', $capturedText);
        $this->assertStringContainsString('Greetings from Joshua Agusan (Alumni Tracer Portal).', $capturedText);
        $this->assertStringContainsString($recoveryLink, $capturedText);
    }

    public function testPasswordResetEmailSanitizesHeaderInjectionAndEscapesHtml(): void
    {
        $emailConfig = new EmailConfig();
        $emailConfig->fromEmail = 'noreply@alumni-tracer.edu.ph';
        $emailConfig->SMTPUser  = '';
        $emailConfig->fromName  = "Admin <script>\r\nBcc: evil@attacker.test";

        $service = new AuthEmailService();
        $built = $service->buildPasswordResetEmail(
            'unknown.user@ustp.edu.ph',
            'https://example.supabase.co/auth/v1/verify?token=safe&type=recovery',
            [
                'First_Name' => '<b>Ana</b>',
                'Last_Name'  => 'Cruz',
                'Role'       => 'head_admin',
            ],
            null,
            $emailConfig
        );

        $this->assertStringNotContainsString("\r", $built['from_name']);
        $this->assertStringNotContainsString("\n", $built['from_name']);
        $this->assertStringNotContainsString('<', $built['from_name']);
        $this->assertStringNotContainsString("\n", $built['subject']);
        $this->assertStringNotContainsString('<b>Ana</b>', $built['html']);
        $this->assertStringContainsString('Hello', $built['html']);
    }

    public function testForgotPasswordEndpointValidatesEmailAndReturnsNeutralMessage(): void
    {
        $disabledSupabase = new SupabaseConfig();
        $disabledSupabase->authEnabled = false;
        Factories::injectMock('config', SupabaseConfig::class, $disabledSupabase);

        try {
            $invalidRes = $this->callFormWithCsrf('POST', 'auth/forgot-password', [
                'email' => 'not-an-email',
            ]);
            $this->assertSame(422, $this->statusOf($invalidRes), $this->rawBodyOf($invalidRes));
            $this->assertFalse($this->jsonOf($invalidRes)['success'] ?? true);

            $validRes = $this->callFormWithCsrf('POST', 'auth/forgot-password', [
                'email' => 'someone@ustp.edu.ph',
            ]);
            $this->assertSame(200, $this->statusOf($validRes), $this->rawBodyOf($validRes));
            $body = $this->jsonOf($validRes);
            $this->assertTrue($body['success'] ?? false);
            $this->assertStringContainsString('If an account with that email exists', (string) ($body['message'] ?? ''));

            // Verify generatePasswordRecoveryLink fails cleanly when Supabase Auth is disabled
            $supabaseAuth = new SupabaseAuthService($disabledSupabase);
            $linkRes = $supabaseAuth->generatePasswordRecoveryLink('someone@ustp.edu.ph', 'http://example.com/');
            $this->assertFalse($linkRes['success']);
            $this->assertSame(0, $linkRes['status']);
        } finally {
            Factories::reset('config');
        }
    }

    public function testResetPasswordAcceptsMultipartFormDataWithoutInvalidJsonException(): void
    {
        $disabledSupabase = new SupabaseConfig();
        $disabledSupabase->authEnabled = false;
        Factories::injectMock('config', SupabaseConfig::class, $disabledSupabase);

        try {
            // Simulate a real browser FormData (multipart/form-data) submission where CI4 leaves body === 'php://input'
            $headers = $this->prepareCsrfHeaders([
                'Content-Type' => 'multipart/form-data; boundary=----GradVisionTestBoundary',
            ]);

            $res = $this->withHeaders($headers)
                ->withBody('php://input')
                ->post('auth/reset-password', [
                    'access_token'     => 'dummy-recovery-jwt',
                    'password'         => 'NewStrongPass2026',
                    'confirm_password' => 'NewStrongPass2026',
                ]);

            // Must NOT fail with 500 HTTPException::forInvalidJSON('Syntax error') — must reach recovery verification (400 JSON)
            $this->assertSame(400, $this->statusOf($res), $this->rawBodyOf($res));
            $body = $this->jsonOf($res);
            $this->assertFalse($body['success'] ?? true);
            $this->assertStringContainsString('Invalid or expired password reset link', (string) ($body['message'] ?? ''));

            // Also verify form-urlencoded submission with mismatched passwords returns 422 cleanly (not 500)
            $mismatchRes = $this->callFormWithCsrf('POST', 'auth/reset-password', [
                'access_token'     => 'dummy-recovery-jwt',
                'password'         => 'NewStrongPass2026',
                'confirm_password' => 'DifferentPass2026',
            ]);
            $this->assertSame(422, $this->statusOf($mismatchRes), $this->rawBodyOf($mismatchRes));
            $this->assertSame('Passwords do not match.', $this->jsonOf($mismatchRes)['message'] ?? '');
        } finally {
            Factories::reset('config');
        }
    }
}
