<?php

namespace Tests\Feature;

use App\Models\Activity_Model;
use App\Services\SystemMonitoringService;
use Tests\Support\PostgresFeatureTestCase;

/**
 * End-to-end verification of the System-Wide Activity Logging & Audit Trail:
 * - Auth lifecycle, secret/PII redaction, and security denials
 * - Server-side module navigation auditing with anti-noise exclusions & deduplication
 * - Alumni, Head Admin, Coordinator, and Developer workflows (CRUD + before/after diffs + exports)
 * - Developer monitoring combined filters, analytics, RBAC enforcement, and audit immutability
 *
 * @internal
 */
final class ActivityAuditTrailTest extends PostgresFeatureTestCase
{
    public function testAuthLifecycleSecurityAndZeroSecretLeakage(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.audit@ustp.edu.ph');
        $secretPassword = 'UltraSecretPassword!9876';
        $wrongPassword = 'WrongSecretPassword!4321';
        $secretOtp = '849201';

        $this->seedUserAccount([
            'First_Name' => 'Audit',
            'Last_Name'  => 'HeadAdmin',
            'Email'      => 'head.audit@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
            'Password'   => password_hash($secretPassword, PASSWORD_BCRYPT),
            'status'     => 'Active',
        ]);

        // 1. Failed login (wrong password)
        $wrongRes = $this->callFormWithCsrf('POST', 'auth/login', [
            'identifier' => 'head.audit@ustp.edu.ph',
            'password'   => $wrongPassword,
        ]);
        $this->assertSame(401, $this->statusOf($wrongRes));

        // 2. Failed login (unknown account)
        $unknownRes = $this->callFormWithCsrf('POST', 'auth/login', [
            'identifier' => 'nobody.unknown@ustp.edu.ph',
            'password'   => $wrongPassword,
        ]);
        $this->assertSame(401, $this->statusOf($unknownRes));

        // 3. Successful login
        $loginRes = $this->callFormWithCsrf('POST', 'auth/login', [
            'identifier' => 'head.audit@ustp.edu.ph',
            'password'   => $secretPassword,
        ]);
        $this->assertSame(200, $this->statusOf($loginRes), $this->rawBodyOf($loginRes));

        // 4. Invalid OTP verification attempt (with seeded active OTP hash -> invalid code must be logged WITHOUT leaking OTP)
        $otpRes = $this->callFormWithCsrf('POST', 'auth/verify-otp', [
            'email' => 'new.alumni@ustp.edu.ph',
            'otp'   => $secretOtp,
        ], [
            'email_otp_data' => [
                'email'      => 'new.alumni@ustp.edu.ph',
                'otp_hash'   => password_hash('111222', PASSWORD_BCRYPT),
                'expires_at' => time() + 300,
                'attempts'   => 0,
            ],
        ]);
        $this->assertContains($this->statusOf($otpRes), [400, 422]);

        // 5. Password reset attempt missing token
        $resetRes = $this->callWithCsrf('POST', 'auth/reset-password', [
            'password'         => 'NewSecretPass!2026',
            'confirm_password' => 'NewSecretPass!2026',
        ]);
        $this->assertContains($this->statusOf($resetRes), [400, 422]);

        // 6. Logout
        $logoutRes = $this->callWithCsrf('POST', 'auth/logout', [], $this->authSession([
            'id'     => 1,
            'name'   => 'Audit HeadAdmin',
            'email'  => 'head.audit@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]));
        $this->assertSame(200, $this->statusOf($logoutRes));

        // Inspect persisted activity rows
        $rows = $this->db->table('activities')->orderBy('id', 'ASC')->get()->getResultArray();
        $this->assertGreaterThanOrEqual(6, count($rows), 'All auth events must be persisted in activities');

        $serializedAll = json_encode($rows) ?: '';
        foreach ([$secretPassword, $wrongPassword, $secretOtp, 'NewSecretPass!2026'] as $secret) {
            $this->assertStringNotContainsString($secret, $serializedAll, "Secret value leaked into activities table: {$secret}");
        }

        // Verify redaction service directly on recovery tokens, JWTs, OTPs, session IDs, Supabase keys
        $sanitized = SystemMonitoringService::sanitizeData([
            'password'       => 'PlainSecret123!',
            'new_password'   => 'AnotherSecret123!',
            'otp'            => '123456',
            'recovery_link'  => 'https://example.supabase.co/auth/v1/verify?token=tok_abc123&type=recovery',
            'session_id'     => 'raw_sess_id_999',
            'note'           => 'Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.signature123 and sb_secret_testkey_999',
            'safe_field'     => 'visible_value',
        ]);
        $this->assertSame('[REDACTED]', $sanitized['password']);
        $this->assertSame('[REDACTED]', $sanitized['new_password']);
        $this->assertSame('[REDACTED]', $sanitized['otp']);
        $this->assertSame('[REDACTED]', $sanitized['recovery_link']);
        $this->assertSame('[REDACTED]', $sanitized['session_id']);
        $this->assertStringNotContainsString('eyJhbGci', (string) $sanitized['note']);
        $this->assertStringNotContainsString('sb_secret_testkey_999', (string) $sanitized['note']);
        $this->assertSame('visible_value', $sanitized['safe_field']);
    }

    public function testPassivePageNavigationDoesNotWriteActivityLogs(): void
    {
        $campusId = $this->seedCampus('Claveria');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');
        $alumniEmail = 'nav.alumni@ustp.edu.ph';
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20250001', 'Email' => $alumniEmail]);
        $alumniUserId = $this->seedUserAccount([
            'First_Name' => 'Nina',
            'Last_Name'  => 'Nav',
            'Email'      => $alumniEmail,
            'Role'       => 'alumni',
            'Campus'     => $campusId,
            'College'    => 'College of Information Technology',
            'account_id' => '20250001',
        ]);
        $alumniSession = $this->authSession([
            'id'         => $alumniUserId,
            'name'       => 'Nina Nav',
            'email'      => $alumniEmail,
            'role'       => 'alumni',
            'campus'     => (string) $campusId,
            'account_id' => '20250001',
        ]);

        // Normal browsing across portal pages, assets, and session checks must NOT bloat activities table
        $this->assertSame(200, $this->statusOf($this->withSession($alumniSession)->get('alumni/Main.html')));
        $this->assertSame(200, $this->statusOf($this->withSession($alumniSession)->get('alumni/Profile.html')));
        $this->assertSame(200, $this->statusOf($this->withSession($alumniSession)->get('alumni/AlumniCommon.css')));
        $this->assertSame(200, $this->statusOf($this->withSession($alumniSession)->get('auth/session')));

        $allRows = $this->db->table('activities')->get()->getResultArray();
        $this->assertCount(0, $allRows, 'Passive page navigation must not create rows in activities table');

        // Unauthorized attempt to access a restricted role page MUST still be logged as a security event
        $deniedRes = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($alumniSession)
            ->get('developer/SystemMonitoring.html');
        $this->assertSame(403, $this->statusOf($deniedRes));

        $secRows = $this->db->table('activities')->where('event_type', 'security')->get()->getResultArray();
        $this->assertCount(1, $secRows, 'Unauthorized restricted page access must still be logged as a security event');
        $this->assertSame('blocked', $secRows[0]['status'] ?? null);
    }

    public function testAlumniWorkflowProfileDiffDigitalIdAndSurveyAudit(): void
    {
        $campusId = $this->seedCampus('Claveria');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');
        $alumniEmail = 'workflow.alumni@ustp.edu.ph';
        $this->seedAlumni($collegeId, $deptId, [
            'alumni_id'      => '20250099',
            'FirstName'      => 'Alex',
            'LastName'       => 'Alumnus',
            'Email'          => $alumniEmail,
            'Contact_Number' => '09171111111',
            'Province'       => 'Misamis Oriental',
            'Municipality'   => 'Claveria',
            'Barangay'       => 'Poblacion',
        ]);
        $alumniUserId = $this->seedUserAccount([
            'First_Name' => 'Alex',
            'Last_Name'  => 'Alumnus',
            'Email'      => $alumniEmail,
            'Role'       => 'alumni',
            'Campus'     => $campusId,
            'College'    => 'College of Information Technology',
            'account_id' => '20250099',
        ]);
        $alumniSession = $this->authSession([
            'id'         => $alumniUserId,
            'first_name' => 'Alex',
            'last_name'  => 'Alumnus',
            'name'       => 'Alex Alumnus',
            'email'      => $alumniEmail,
            'role'       => 'alumni',
            'campus'     => (string) $campusId,
            'account_id' => '20250099',
        ]);

        // 1. Profile update -> must capture before/after diff
        $updateRes = $this->callWithCsrf('POST', 'alumni/update', [
            'email'          => $alumniEmail,
            'contact_number' => '09172222222',
            'municipality'   => 'Cagayan de Oro',
        ], $alumniSession);
        $this->assertSame(200, $this->statusOf($updateRes), $this->rawBodyOf($updateRes));

        // 2. Digital ID view
        $idRes = $this->withSession($alumniSession)->get('alumni/my-digital-id');
        $this->assertSame(200, $this->statusOf($idRes), $this->rawBodyOf($idRes));

        // 3. Survey submission
        $survey = $this->seedSurveyWithEmploymentQuestion($campusId);
        $submitRes = $this->callWithCsrf('POST', "surveys/{$survey['survey_id']}/responses", [
            'privacy_consent' => true,
            'answers'         => [
                [
                    'question_id' => $survey['question_id'],
                    'choice_id'   => $survey['choices']['Unemployed'],
                ],
            ],
        ], $alumniSession);
        $this->assertSame(200, $this->statusOf($submitRes), $this->rawBodyOf($submitRes));

        $profileRow = $this->db->table('activities')->where('action', 'Updated Profile')->get()->getRowArray();
        $this->assertIsArray($profileRow);
        $profileDetails = json_decode((string) ($profileRow['details'] ?? '{}'), true);
        $this->assertSame('09171111111', $profileDetails['before']['Contact_Number'] ?? null);
        $this->assertSame('09172222222', $profileDetails['after']['Contact_Number'] ?? null);

        $idRow = $this->db->table('activities')->where('action', 'Viewed Digital Alumni ID')->get()->getRowArray();
        $this->assertIsArray($idRow);
        $this->assertSame('digital_id', $idRow['module'] ?? null);

        $surveyRow = $this->db->table('activities')->where('action', 'Survey Submitted')->get()->getRowArray();
        $this->assertIsArray($surveyRow);
        $this->assertSame('surveys', $surveyRow['module'] ?? null);
    }

    public function testHeadAdminCrudExportsAndHistoricalPreservationOnDelete(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.crud@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');
        $purposeId = $this->seedPaymentPurpose('alumni_id', 'Alumni ID Fee', 150.0);

        $headId = $this->seedUserAccount([
            'First_Name' => 'Hector',
            'Last_Name'  => 'Head',
            'Email'      => 'head.crud@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'name'   => 'Hector Head',
            'email'  => 'head.crud@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        // 1. Event Create -> Update (diff) -> Delete (historical logs preserved)
        $evCreate = $this->callWithCsrf('POST', 'events/create', [
            'name'     => 'Alumni Homecoming 2026',
            'date'     => date('Y-m-d', strtotime('+20 days')),
            'time'     => '09:00',
            'time_end' => '12:00',
            'location' => 'Main Hall',
            'status'   => 'upcoming',
        ], $headSession);
        $this->assertSame(201, $this->statusOf($evCreate), $this->rawBodyOf($evCreate));
        $eventId = (int) ($this->jsonOf($evCreate)['data']['id'] ?? 0);
        $this->assertGreaterThan(0, $eventId);

        $evUpdate = $this->callWithCsrf('PUT', "events/update/{$eventId}", [
            'name'     => 'Grand Alumni Homecoming 2026',
            'date'     => date('Y-m-d', strtotime('+20 days')),
            'time'     => '09:00',
            'time_end' => '12:00',
            'location' => 'Gymnasium',
            'status'   => 'upcoming',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($evUpdate), $this->rawBodyOf($evUpdate));

        $evDelete = $this->callWithCsrf('DELETE', "events/delete/{$eventId}", null, $headSession);
        $this->assertSame(200, $this->statusOf($evDelete), $this->rawBodyOf($evDelete));

        $eventLogs = $this->db->table('activities')
            ->where('module', 'events')
            ->where('affected_record_id', (string) $eventId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(3, $eventLogs, 'Create, Update, and Delete event logs must all persist even after event deletion');
        $updDetails = json_decode((string) ($eventLogs[1]['details'] ?? '{}'), true);
        $this->assertSame('Main Hall', $updDetails['before']['Location'] ?? null);
        $this->assertSame('Gymnasium', $updDetails['after']['Location'] ?? null);

        // 2. Alumni Create
        $alumniCreate = $this->callFormWithCsrf('POST', 'alumni/create', [
            'firstName'      => 'Maria',
            'lastName'       => 'Santos',
            'graduationYear' => '2025',
            'status'         => 'active',
            'college'        => 'College of Information Technology',
            'course'         => 'BS Information Technology',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($alumniCreate), $this->rawBodyOf($alumniCreate));

        $createdAlumniLog = $this->db->table('activities')->where('action', 'Created Alumni Record')->get()->getRowArray();
        $this->assertIsArray($createdAlumniLog);
        $this->assertSame('alumni', $createdAlumniLog['module'] ?? null);

        // 3. Survey Update + Next Batch + Allow Multiple + Status Change
        $survey = $this->seedSurveyWithEmploymentQuestion($campusId, ['status' => 'open']);
        $sid = $survey['survey_id'];
        $this->assertSame(200, $this->statusOf($this->callWithCsrf('POST', "surveys/{$sid}/update", ['title' => 'Updated Tracer Survey'], $headSession)));
        $this->assertSame(200, $this->statusOf($this->callWithCsrf('POST', "surveys/{$sid}/next-batch", [], $headSession)));
        $this->assertSame(200, $this->statusOf($this->callWithCsrf('POST', "surveys/{$sid}/allow-multiple", ['allowed' => false], $headSession)));
        $this->assertSame(200, $this->statusOf($this->callWithCsrf('POST', "surveys/{$sid}/status", ['status' => 'closed'], $headSession)));

        $surveyActions = array_column(
            $this->db->table('activities')->select('action')->where('module', 'surveys')->get()->getResultArray(),
            'action'
        );
        $this->assertContains('Updated Survey', $surveyActions);
        $this->assertContains('Opened New Survey Cycle', $surveyActions);
        $this->assertContains('Updated Survey Multiple-Response Setting', $surveyActions);
        $this->assertContains('Updated Survey Status', $surveyActions);

        // 4. Payment CSV export logging
        $this->seedPayment($purposeId, ['campus_id' => $campusId, 'college_id' => $collegeId, 'status' => 'verified']);
        $exportRes = $this->withSession($headSession)->get('staff/payments/export');
        $this->assertSame(200, $this->statusOf($exportRes));
        $payExportLog = $this->db->table('activities')->where('action', 'export_payments_csv')->get()->getRowArray();
        $this->assertIsArray($payExportLog);
        $this->assertSame('payments', $payExportLog['module'] ?? null);
    }

    public function testCoordinatorWorkflowAndBlockedCrossCollegeAudit(): void
    {
        $campusId = $this->seedCampus('Claveria');
        $citcId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $ceaId = $this->seedCollege($campusId, 'College of Engineering', 'CEA');
        $purposeId = $this->seedPaymentPurpose('alumni_id', 'Alumni ID Fee', 150.0);

        $coordEmail = 'coord.audit@ustp.edu.ph';
        $coordId = $this->seedUserAccount([
            'First_Name' => 'Cora',
            'Last_Name'  => 'Coord',
            'Email'      => $coordEmail,
            'Role'       => 'coordinator',
            'Campus'     => $campusId,
            'College'    => 'College of Information Technology',
        ]);
        $this->seedStaff($campusId, [
            'College_ID' => $citcId,
            'First_Name' => 'Cora',
            'Last_Name'  => 'Coord',
            'Email'      => $coordEmail,
            'Role'       => 'Coordinator',
        ]);
        $coordSession = $this->authSession([
            'id'      => $coordId,
            'name'    => 'Cora Coord',
            'email'   => $coordEmail,
            'role'    => 'coordinator',
            'campus'  => (string) $campusId,
            'college' => 'College of Information Technology',
        ]);

        // 1. Assigned college survey follow-up lookup
        $survey = $this->seedSurveyWithEmploymentQuestion($campusId);
        $followUpRes = $this->withSession($coordSession)->get("coordinator/surveys/{$survey['survey_id']}/non-respondents");
        $this->assertSame(200, $this->statusOf($followUpRes), $this->rawBodyOf($followUpRes));

        // 2. Blocked cross-college payment modification
        $ceaPaymentId = $this->seedPayment($purposeId, [
            'campus_id'  => $campusId,
            'college_id' => $ceaId,
            'status'     => 'pending',
        ]);
        $blockedRes = $this->callWithCsrf('POST', 'staff/payments/update', [
            'payment_id' => $ceaPaymentId,
            'notes'      => 'Cross-college tamper',
        ], $coordSession);
        $this->assertSame(403, $this->statusOf($blockedRes));

        $followUpLog = $this->db->table('activities')->where('action', 'Viewed Survey Non-Respondents')->get()->getRowArray();
        $this->assertIsArray($followUpLog);
        $this->assertSame('coordinator', strtolower((string) ($followUpLog['user_role'] ?? '')));

        $blockedLog = $this->db->table('activities')
            ->where('action', 'Blocked Cross-College Payment Modification')
            ->get()
            ->getRowArray();
        $this->assertIsArray($blockedLog);
        $this->assertSame('security', $blockedLog['event_type'] ?? null);
        $this->assertSame('blocked', $blockedLog['status'] ?? null);
    }

    public function testDeveloperMonitoringRbacCombinedFiltersAnalyticsAndImmutability(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.rbac@ustp.edu.ph');
        $devId = $this->seedUserAccount([
            'First_Name' => 'Devon',
            'Last_Name'  => 'Developer',
            'Email'      => 'dev.audit@ustp.edu.ph',
            'Role'       => 'developer',
            'Campus'     => null,
        ]);
        $headId = $this->seedUserAccount([
            'First_Name' => 'Holly',
            'Last_Name'  => 'Head',
            'Email'      => 'head.rbac@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);

        $devSession = $this->authSession([
            'id'    => $devId,
            'name'  => 'Devon Developer',
            'email' => 'dev.audit@ustp.edu.ph',
            'role'  => 'developer',
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'name'   => 'Holly Head',
            'email'  => 'head.rbac@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        // 1. Non-developer MUST get 403 on Developer monitoring endpoints & denial MUST be logged
        foreach (['developer/monitoring/overview', 'developer/monitoring/activities', 'developer/monitoring/errors'] as $ep) {
            $denied = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->withSession($headSession)
                ->get($ep);
            $this->assertSame(403, $this->statusOf($denied), "Head Admin must receive 403 on {$ep}");
        }

        // 2. Audit log deletion endpoint MUST return 403 and log blocked attempt
        $delAttempt = $this->callWithCsrf('POST', 'activity/delete', ['id' => 1], $devSession);
        $this->assertSame(403, $this->statusOf($delAttempt));
        $blockedDeleteLog = $this->db->table('activities')
            ->where('action', 'Blocked Activity Log Deletion Attempt')
            ->get()
            ->getRowArray();
        $this->assertIsArray($blockedDeleteLog);
        $this->assertSame('blocked', $blockedDeleteLog['status'] ?? null);

        // 3. Developer creates, updates, and deletes a Campus -> historical logs preserved
        $createCampus = $this->callWithCsrf('POST', 'developer/campuses', [
            'schoolName'   => 'USTP',
            'abbreviation' => 'USTP-TEST',
            'campus'       => 'Jasaan',
            'address'      => 'Jasaan, Misamis Oriental',
        ], $devSession);
        $this->assertSame(200, $this->statusOf($createCampus), $this->rawBodyOf($createCampus));
        $createdCampusRow = $this->db->table('campuses')->where('Campus', 'Jasaan')->get()->getRowArray();
        $newCampusId = (int) ($createdCampusRow['Campus_ID'] ?? 0);
        $this->assertGreaterThan(0, $newCampusId);

        $updateCampus = $this->callWithCsrf('POST', 'developer/campuses', [
            'id'           => $newCampusId,
            'schoolName'   => 'USTP',
            'abbreviation' => 'USTP-JAS',
            'campus'       => 'Jasaan Campus',
            'address'      => 'Lower Jasaan, Misamis Oriental',
        ], $devSession);
        $this->assertSame(200, $this->statusOf($updateCampus), $this->rawBodyOf($updateCampus));

        $deleteCampus = $this->callWithCsrf('DELETE', "developer/campuses/{$newCampusId}", null, $devSession);
        $this->assertSame(200, $this->statusOf($deleteCampus), $this->rawBodyOf($deleteCampus));

        // 4. Deleting a user account preserves their historical activity rows
        Activity_Model::record('Head Admin Pre-Delete Action', 'alumni', 'Performed before account deletion.', ['user_id' => $headId, 'user_name' => 'Holly Head', 'user_role' => 'head_admin', 'campus_id' => $campusId]);
        $this->db->table('user_accounts')->where('id', $headId)->delete();
        $preservedUserLog = $this->db->table('activities')->where('action', 'Head Admin Pre-Delete Action')->get()->getRowArray();
        $this->assertIsArray($preservedUserLog, 'Deleting a user account must preserve historical activity rows');

        // 5. Developer monitoring overview returns real DB-backed KPIs & new chart datasets
        $ovRes = $this->withSession($devSession)->get('developer/monitoring/overview?datePreset=30d');
        $this->assertSame(200, $this->statusOf($ovRes), $this->rawBodyOf($ovRes));
        $ovData = $this->jsonOf($ovRes)['data'] ?? [];
        $this->assertGreaterThan(0, (int) ($ovData['kpis']['totalActivities'] ?? 0));
        $this->assertGreaterThan(0, (int) ($ovData['kpis']['todayActivities'] ?? 0));
        $this->assertGreaterThanOrEqual(4, (int) ($ovData['kpis']['unauthorizedAttempts'] ?? 0));
        $this->assertArrayHasKey('mostAccessedModules', $ovData['charts'] ?? []);
        $this->assertArrayHasKey('mostFrequentActions', $ovData['charts'] ?? []);
        $this->assertArrayHasKey('securityTrendsOverTime', $ovData['charts'] ?? []);
        $this->assertArrayHasKey('modules', $ovData['lookups'] ?? []);

        // 6. Combined SQL filters (tab=security, eventType, role, status, module, perPage)
        $secRes = $this->withSession($devSession)->get('developer/monitoring/activities?tab=security&status=blocked&perPage=50');
        $this->assertSame(200, $this->statusOf($secRes), $this->rawBodyOf($secRes));
        $secRows = $this->jsonOf($secRes)['data']['rows'] ?? [];
        $this->assertNotEmpty($secRows, 'Security tab filter must return blocked security events');
        foreach ($secRows as $r) {
            $this->assertSame('blocked', strtolower((string) ($r['status'] ?? '')));
        }

        $campusModRes = $this->withSession($devSession)->get('developer/monitoring/activities?role=developer&module=campuses&eventType=action&sort=oldest');
        $this->assertSame(200, $this->statusOf($campusModRes), $this->rawBodyOf($campusModRes));
        $campusRows = $this->jsonOf($campusModRes)['data']['rows'] ?? [];
        $this->assertCount(3, $campusRows, 'Combined developer + campuses + action filters must return Create/Update/Delete rows');

        // 7. Scoped activity/recent for Head Admin must NOT expose Developer or security audit rows
        $headId2 = $this->seedUserAccount([
            'First_Name' => 'Helen',
            'Last_Name'  => 'Scoped',
            'Email'      => 'helen.scoped@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);
        $headSession2 = $this->authSession([
            'id'     => $headId2,
            'name'   => 'Helen Scoped',
            'email'  => 'helen.scoped@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);
        $recentRes = $this->withSession($headSession2)->get('activity/recent?limit=50');
        $this->assertSame(200, $this->statusOf($recentRes), $this->rawBodyOf($recentRes));
        $recentActs = $this->jsonOf($recentRes)['activities'] ?? [];
        foreach ($recentActs as $act) {
            $this->assertNotSame('developer', strtolower((string) ($act['user_type'] ?? '')), 'Head Admin activity/recent must not expose Developer logs');
            $this->assertNotSame('security', strtolower((string) ($act['category'] ?? '')), 'Head Admin activity/recent must not expose security audit logs');
        }
    }
}
