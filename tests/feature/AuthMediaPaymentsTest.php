<?php

namespace Tests\Feature;

use Tests\Support\PostgresFeatureTestCase;

/**
 * End-to-end verification of:
 *  1. Alumni registration lifecycle (OTP guard, RA 10173 consent, optional sex capture, bcrypt hashing, login).
 *  2. Private media BOLA/IDOR enforcement (employment proof isolation, sandbox CSP, privacy audit log)
 *     and dynamic campus-configured Digital Alumni ID signatory metadata.
 *  3. Payments lifecycle (validation, duplicate channel_reference & Alumni ID guards, RBAC & cross-campus
 *     isolation, Head Admin verification auto-assigning Alumni ID, GROUP BY statistics, and XLSX export).
 *
 * @internal
 */
final class AuthMediaPaymentsTest extends PostgresFeatureTestCase
{
    /** @var list<string> */
    private array $filesToCleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->filesToCleanup as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->filesToCleanup = [];
        parent::tearDown();
    }

    public function testAlumniSignupLifecycleOptionalSexOtpAndPrivacyConsent(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.signup@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $alumni1Id = $this->seedAlumni($collegeId, $deptId, [
            'alumni_id'      => null,
            'FirstName'      => 'Clarisse',
            'LastName'       => 'Mendoza',
            'Email'          => null,
            'GraduationYear' => '2024',
            'Status'         => 'pending',
        ]);
        $alumni2Id = $this->seedAlumni($collegeId, $deptId, [
            'alumni_id'      => null,
            'FirstName'      => 'Rafael',
            'LastName'       => 'Navarro',
            'Email'          => null,
            'GraduationYear' => '2024',
            'Status'         => 'pending',
        ]);

        $basePayload = [
            'first_name'       => 'Clarisse',
            'last_name'        => 'Mendoza',
            'suffix'           => '',
            'campus_id'        => (string) $campusId,
            'campus_name'      => 'Claveria',
            'college'          => 'College of Information Technology',
            'course'           => 'BS Information Technology',
            'graduation_year'  => '2024',
            'province'         => 'Misamis Oriental',
            'municipality'     => 'Claveria',
            'barangay'         => 'Poblacion',
            'contact_number'   => '09171234567',
            'email'            => 'clarisse.mendoza@ustp.edu.ph',
            'password'         => 'Clarisse2026!',
            'confirm_password' => 'Clarisse2026!',
            'privacy_consent'  => '1',
            'sex'              => 'Female',
        ];

        // 1. Reject signup when OTP has not been verified in session (403)
        session()->remove('email_verified_email');
        $noOtpRes = $this->callFormWithCsrf('POST', 'auth/signup', $basePayload);
        $this->assertSame(403, $this->statusOf($noOtpRes), $this->rawBodyOf($noOtpRes));

        // 2. Reject invalid sex option (422)
        $badSexRes = $this->callFormWithCsrf('POST', 'auth/signup', array_merge($basePayload, [
            'sex' => 'InvalidChoice',
        ]), ['email_verified_email' => 'clarisse.mendoza@ustp.edu.ph']);
        $this->assertSame(422, $this->statusOf($badSexRes), $this->rawBodyOf($badSexRes));

        // 3. Reject signup when RA 10173 privacy consent is not accepted (422)
        $noConsentRes = $this->callFormWithCsrf('POST', 'auth/signup', array_merge($basePayload, [
            'privacy_consent' => '0',
        ]), ['email_verified_email' => 'clarisse.mendoza@ustp.edu.ph']);
        $this->assertSame(422, $this->statusOf($noConsentRes), $this->rawBodyOf($noConsentRes));

        // 4. Valid signup with optional sex = 'Female' succeeds, stores sex + consent_accepted_at + bcrypt hash
        $okRes = $this->callFormWithCsrf('POST', 'auth/signup', $basePayload, [
            'email_verified_email' => 'clarisse.mendoza@ustp.edu.ph',
        ]);
        $this->assertSame(200, $this->statusOf($okRes), $this->rawBodyOf($okRes));
        $this->assertTrue(($this->jsonOf($okRes)['success'] ?? false) === true);

        $savedAlumni1 = $this->db->table('alumni')->where('id', $alumni1Id)->get()->getRowArray();
        $this->assertSame('Female', (string) ($savedAlumni1['sex'] ?? ''));
        $this->assertSame('clarisse.mendoza@ustp.edu.ph', strtolower((string) ($savedAlumni1['Email'] ?? '')));
        $this->assertNotEmpty($savedAlumni1['consent_accepted_at'] ?? null);

        $savedAcc1 = $this->db->table('user_accounts')->where('Email', 'clarisse.mendoza@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($savedAcc1);
        $this->assertTrue(password_verify('Clarisse2026!', (string) ($savedAcc1['Password'] ?? '')));

        // 5. Newly registered alumnus can immediately sign in
        $loginRes = $this->callFormWithCsrf('POST', 'auth/login', [
            'identifier' => 'clarisse.mendoza@ustp.edu.ph',
            'password'   => 'Clarisse2026!',
        ]);
        $this->assertSame(200, $this->statusOf($loginRes), $this->rawBodyOf($loginRes));
        $this->assertTrue(($this->jsonOf($loginRes)['success'] ?? false) === true);

        // 6. Optional blank sex ('') succeeds and keeps alumni.sex NULL (RA 10173 minimization)
        $okBlankSex = $this->callFormWithCsrf('POST', 'auth/signup', array_merge($basePayload, [
            'first_name'       => 'Rafael',
            'last_name'        => 'Navarro',
            'email'            => 'rafael.navarro@ustp.edu.ph',
            'password'         => 'Rafael2026!',
            'confirm_password' => 'Rafael2026!',
            'sex'              => '',
        ]), ['email_verified_email' => 'rafael.navarro@ustp.edu.ph']);
        $this->assertSame(200, $this->statusOf($okBlankSex), $this->rawBodyOf($okBlankSex));

        $savedAlumni2 = $this->db->table('alumni')->where('id', $alumni2Id)->get()->getRowArray();
        $this->assertNull($savedAlumni2['sex'] ?? null, 'Blank optional sex must remain NULL');
    }

    public function testPrivateMediaBolaControlsAndDynamicCampusDigitalIdSignatory(): void
    {
        $campusA = $this->seedCampus('Claveria', 'USTP-C', 'head.media.a@ustp.edu.ph');
        $this->db->table('campuses')->where('Campus_ID', $campusA)->update([
            'alumni_assoc_name'  => 'USTPAA-CLAVERIA CHAPTER',
            'id_signatory_name'  => 'DR. ELENA M. CRUZ',
            'id_signatory_title' => 'USTPAA-CLAVERIA PRESIDENT',
        ]);
        $collegeA = $this->seedCollege($campusA, 'College of Engineering', 'CE');
        $deptA = $this->seedDepartment($campusA, $collegeA, 'BS Civil Engineering', 'BSCE');

        $campusB = $this->seedCampus('Villanueva', 'USTP-V', 'head.media.b@ustp.edu.ph');
        $collegeB = $this->seedCollege($campusB, 'College of Technology', 'CT');
        $deptB = $this->seedDepartment($campusB, $collegeB, 'BS Electronics', 'BSEL');

        $headAId = $this->seedUserAccount(['Email' => 'head.media.a@ustp.edu.ph', 'Role' => 'head_admin', 'Campus' => $campusA]);
        $this->seedStaff($campusA, ['Email' => 'head.media.a@ustp.edu.ph', 'Role' => 'Head Admin']);
        $headASession = $this->authSession(['id' => $headAId, 'email' => 'head.media.a@ustp.edu.ph', 'role' => 'head_admin', 'campus' => (string) $campusA]);

        $headBId = $this->seedUserAccount(['Email' => 'head.media.b@ustp.edu.ph', 'Role' => 'head_admin', 'Campus' => $campusB]);
        $this->seedStaff($campusB, ['Email' => 'head.media.b@ustp.edu.ph', 'Role' => 'Head Admin']);
        $headBSession = $this->authSession(['id' => $headBId, 'email' => 'head.media.b@ustp.edu.ph', 'role' => 'head_admin', 'campus' => (string) $campusB]);

        $alumniA1Pk = $this->seedAlumni($collegeA, $deptA, [
            'alumni_id' => '20247001',
            'FirstName' => 'Sofia',
            'LastName'  => 'Ramos',
            'Email'     => 'sofia.media@ustp.edu.ph',
            'Status'    => 'active',
            'sex'       => 'Female',
        ]);
        $alumniA1UserId = $this->seedUserAccount([
            'Email'      => 'sofia.media@ustp.edu.ph',
            'Role'       => 'alumni',
            'account_id' => '20247001',
            'Campus'     => $campusA,
        ]);
        $alumniA1Session = $this->authSession([
            'id'         => $alumniA1UserId,
            'email'      => 'sofia.media@ustp.edu.ph',
            'role'       => 'alumni',
            'account_id' => '20247001',
            'campus'     => (string) $campusA,
        ]);

        $this->seedAlumni($collegeA, $deptA, [
            'alumni_id' => '20247002',
            'FirstName' => 'Other',
            'LastName'  => 'Alumnus',
            'Email'     => 'other.media@ustp.edu.ph',
            'Status'    => 'active',
        ]);
        $otherUserId = $this->seedUserAccount([
            'Email'      => 'other.media@ustp.edu.ph',
            'Role'       => 'alumni',
            'account_id' => '20247002',
            'Campus'     => $campusA,
        ]);
        $otherAlumniSession = $this->authSession([
            'id'         => $otherUserId,
            'email'      => 'other.media@ustp.edu.ph',
            'role'       => 'alumni',
            'account_id' => '20247002',
            'campus'     => (string) $campusA,
        ]);

        // Seed a real local private employment proof PDF under WRITEPATH . 'uploads/employment_proofs'
        $proofDir = rtrim(WRITEPATH, "\\/") . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'employment_proofs';
        if (! is_dir($proofDir)) {
            mkdir($proofDir, 0775, true);
        }
        $storedName = 'test_proof_' . bin2hex(random_bytes(4)) . '.pdf';
        $absFile = $proofDir . DIRECTORY_SEPARATOR . $storedName;
        $pdfStub = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<<>>\n%%EOF\n";
        file_put_contents($absFile, $pdfStub);
        $this->filesToCleanup[] = $absFile;

        $this->db->table('alumni_files')->insert([
            'Alumni_ID'     => $alumniA1Pk,
            'File_Type'     => 'employment_proof',
            'Original_Name' => 'coe_sofia.pdf',
            'Stored_Name'   => $storedName,
            'File_Path'     => 'employment_proofs/' . $storedName,
            'Mime_Type'     => 'application/pdf',
            'File_Size'     => strlen($pdfStub),
        ]);

        // 1. Unauthenticated request is rejected (401)
        $unauth = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get('alumni/employment-proof?alumni_id=' . $alumniA1Pk);
        $this->assertContains($this->statusOf($unauth), [401, 302]);

        // 2. Peer alumnus BOLA attempt is blocked (403)
        $peerBola = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($otherAlumniSession)
            ->get('alumni/employment-proof?alumni_id=' . $alumniA1Pk);
        $this->assertSame(403, $this->statusOf($peerBola), 'Another alumnus must be blocked from viewing peer employment proof');

        // 3. Cross-campus Head Admin BOLA attempt is blocked (403)
        $crossCampus = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($headBSession)
            ->get('alumni/employment-proof?alumni_id=' . $alumniA1Pk);
        $this->assertSame(403, $this->statusOf($crossCampus), 'Campus B Head Admin must be blocked from Campus A employment proof');

        // 4. Owning alumnus can fetch their own PDF with strict sandbox CSP + no-store headers
        $ownRes = $this->withSession($alumniA1Session)->get('alumni/employment-proof');
        $this->assertSame(200, $this->statusOf($ownRes), $this->rawBodyOf($ownRes));
        $this->assertStringStartsWith('%PDF-', $this->rawBodyOf($ownRes));
        $this->assertSame('sandbox', $ownRes->response()->getHeaderLine('Content-Security-Policy'));
        $this->assertSame('nosniff', $ownRes->response()->getHeaderLine('X-Content-Type-Options'));

        // 5. Same-campus Head Admin can view proof AND triggers privacy_audit activity entry
        $staffView = $this->withSession($headASession)->get('alumni/employment-proof?alumni_id=' . $alumniA1Pk);
        $this->assertSame(200, $this->statusOf($staffView));
        $auditCount = $this->db->table('activities')
            ->where('category', 'privacy_audit')
            ->where('affected_record_id', (string) $alumniA1Pk)
            ->countAllResults();
        $this->assertGreaterThanOrEqual(1, $auditCount, 'Staff access to private proof must record a privacy_audit log');

        // 6. Dynamic campus signatory metadata returned by GET alumni/my-digital-id (no hardcoded signatory)
        $idRes = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($alumniA1Session)
            ->get('alumni/my-digital-id');
        $this->assertSame(200, $this->statusOf($idRes), $this->rawBodyOf($idRes));
        $idJson = $this->jsonOf($idRes);
        $this->assertTrue($idJson['available'] ?? false);
        $this->assertSame('USTPAA-CLAVERIA CHAPTER', (string) ($idJson['alumni']['assoc_name'] ?? ''));
        $this->assertSame('DR. ELENA M. CRUZ', (string) ($idJson['alumni']['signatory_name'] ?? ''));
        $this->assertSame('USTPAA-CLAVERIA PRESIDENT', (string) ($idJson['alumni']['signatory_title'] ?? ''));
    }

    public function testPaymentsLifecycleValidationCrossCampusScopingAndExcelExport(): void
    {
        $campusA = $this->seedCampus('Campus A Pay', 'CAP', 'head.pay.a@ustp.edu.ph');
        $collegeA = $this->seedCollege($campusA, 'College of Computing', 'CC');
        $deptA = $this->seedDepartment($campusA, $collegeA, 'BSIT', 'BSIT');

        $campusB = $this->seedCampus('Campus B Pay', 'CBP', 'head.pay.b@ustp.edu.ph');

        $headAId = $this->seedUserAccount(['Email' => 'head.pay.a@ustp.edu.ph', 'Role' => 'head_admin', 'Campus' => $campusA]);
        $this->seedStaff($campusA, ['Email' => 'head.pay.a@ustp.edu.ph', 'Role' => 'Head Admin']);
        $headASession = $this->authSession(['id' => $headAId, 'email' => 'head.pay.a@ustp.edu.ph', 'role' => 'head_admin', 'campus' => (string) $campusA]);

        $headBId = $this->seedUserAccount(['Email' => 'head.pay.b@ustp.edu.ph', 'Role' => 'head_admin', 'Campus' => $campusB]);
        $this->seedStaff($campusB, ['Email' => 'head.pay.b@ustp.edu.ph', 'Role' => 'Head Admin']);
        $headBSession = $this->authSession(['id' => $headBId, 'email' => 'head.pay.b@ustp.edu.ph', 'role' => 'head_admin', 'campus' => (string) $campusB]);

        $coordAId = $this->seedUserAccount([
            'Email'   => 'coord.pay.a@ustp.edu.ph',
            'Role'    => 'coordinator',
            'Campus'  => $campusA,
            'College' => 'College of Computing',
        ]);
        $this->seedStaff($campusA, ['College_ID' => $collegeA, 'Email' => 'coord.pay.a@ustp.edu.ph', 'Role' => 'Coordinator']);
        $coordASession = $this->authSession([
            'id'      => $coordAId,
            'email'   => 'coord.pay.a@ustp.edu.ph',
            'role'    => 'coordinator',
            'campus'  => (string) $campusA,
            'college' => 'College of Computing',
        ]);

        $this->db->table('payment_purposes')->insert([
            'code'           => 'alumni_id',
            'name'           => 'Alumni ID Fee',
            'is_active'      => true,
            'default_amount' => 250.00,
        ]);
        $purposeId = (int) $this->db->insertID();

        $alumniPk = $this->seedAlumni($collegeA, $deptA, [
            'alumni_id'      => null,
            'FirstName'      => 'Diego',
            'LastName'       => 'Santos',
            'Email'          => 'diego.pay@ustp.edu.ph',
            'GraduationYear' => '2025',
            'Status'         => 'pending',
        ]);

        // 1. Validation: zero amount rejected (400), GCash missing channel_reference rejected (422)
        $badAmt = $this->callWithCsrf('POST', 'staff/payments/create', [
            'payer_name'         => 'Diego Santos',
            'amount'             => 0,
            'payment_method'     => 'cash',
            'payment_purpose_id' => $purposeId,
        ], $coordASession);
        $this->assertSame(400, $this->statusOf($badAmt));

        $missingRef = $this->callWithCsrf('POST', 'staff/payments/create', [
            'payer_name'         => 'Diego Santos',
            'amount'             => 250,
            'payment_method'     => 'gcash',
            'payment_purpose_id' => $purposeId,
        ], $coordASession);
        $this->assertSame(422, $this->statusOf($missingRef));

        // 2. Coordinator records a valid Alumni ID GCash payment (status starts as pending)
        $createRes = $this->callWithCsrf('POST', 'staff/payments/create', [
            'alumni_id'          => $alumniPk,
            'payer_name'         => 'Diego Santos',
            'payer_email'        => 'diego.pay@ustp.edu.ph',
            'amount'             => 250,
            'payment_method'     => 'gcash',
            'channel_reference'  => 'GCASH-2026-884422',
            'payment_purpose_id' => $purposeId,
        ], $coordASession);
        $this->assertContains($this->statusOf($createRes), [200, 201], $this->rawBodyOf($createRes));
        $createdJson = $this->jsonOf($createRes);
        $this->assertTrue($createdJson['success'] ?? false);

        $paymentRow = $this->db->table('payments')->where('channel_reference', 'GCASH-2026-884422')->get()->getRowArray();
        $this->assertIsArray($paymentRow);
        $paymentId = (int) $paymentRow['id'];
        $this->assertSame('pending', (string) $paymentRow['status']);
        $this->assertSame($campusA, (int) $paymentRow['campus_id']);

        // 3. Duplicate channel_reference under same payment_method rejected (409)
        $dupRef = $this->callWithCsrf('POST', 'staff/payments/create', [
            'payer_name'         => 'Another Payer',
            'amount'             => 250,
            'payment_method'     => 'gcash',
            'channel_reference'  => 'gcash-2026-884422',
            'payment_purpose_id' => $purposeId,
        ], $headASession);
        $this->assertSame(409, $this->statusOf($dupRef), 'Duplicate GCash channel reference must be rejected with 409');

        // 4. Coordinator cannot self-verify payment (403); Campus B Head Admin cannot verify Campus A payment (403)
        $coordVerify = $this->callWithCsrf('POST', 'staff/payments/update-status', [
            'payment_id' => $paymentId,
            'status'     => 'verified',
        ], $coordASession);
        $this->assertSame(403, $this->statusOf($coordVerify), 'Coordinator must not be allowed to verify payments');

        $crossVerify = $this->callWithCsrf('POST', 'staff/payments/update-status', [
            'payment_id' => $paymentId,
            'status'     => 'verified',
        ], $headBSession);
        $this->assertSame(403, $this->statusOf($crossVerify), 'Campus B Head Admin must not verify Campus A payments');

        // 5. Campus A Head Admin verifies payment — auto-generates Alumni ID & records verified status
        $verifyRes = $this->callWithCsrf('POST', 'staff/payments/update-status', [
            'payment_id' => $paymentId,
            'status'     => 'verified',
            'notes'      => 'Verified against GCash statement',
        ], $headASession);
        $this->assertSame(200, $this->statusOf($verifyRes), $this->rawBodyOf($verifyRes));
        $verifyJson = $this->jsonOf($verifyRes);
        $this->assertTrue(($verifyJson['success'] ?? false) === true);
        $this->assertNotEmpty($verifyJson['generated_alumni_id'] ?? null, 'Verifying Alumni ID payment must return generated_alumni_id');

        $updatedPayment = $this->db->table('payments')->where('id', $paymentId)->get()->getRowArray();
        $this->assertSame('verified', strtolower((string) ($updatedPayment['status'] ?? '')));

        $updatedAlumni = $this->db->table('alumni')->where('id', $alumniPk)->get()->getRowArray();
        $this->assertSame((string) $verifyJson['generated_alumni_id'], (string) ($updatedAlumni['alumni_id'] ?? ''), 'Verifying Alumni ID payment must persist generated Alumni ID on alumni record');

        // 6. GET staff/payments-data statistics work cleanly (no GROUP BY error) & isolate campuses
        $statsA = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($headASession)
            ->get('staff/payments-data');
        $this->assertSame(200, $this->statusOf($statsA), $this->rawBodyOf($statsA));
        $jsonA = $this->jsonOf($statsA);
        $this->assertCount(1, $jsonA['payments'] ?? []);
        $this->assertEquals(250.0, (float) ($jsonA['statistics']['total_revenue'] ?? 0));

        $statsB = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($headBSession)
            ->get('staff/payments-data');
        $this->assertSame(200, $this->statusOf($statsB), $this->rawBodyOf($statsB));
        $this->assertCount(0, $this->jsonOf($statsB)['payments'] ?? [], 'Campus B must see 0 Campus A payments');

        // 7. Payment Excel export streams a valid XLSX binary (PK...)
        $today = date('Y-m-d');
        $xlsxRes = $this->withSession($headASession)
            ->get("staff/payments/export-excel?date_from={$today}&date_to={$today}");
        $this->assertSame(200, $this->statusOf($xlsxRes), $this->rawBodyOf($xlsxRes));
        $this->assertStringStartsWith('PK', $this->rawBodyOf($xlsxRes), 'Payment Excel export must return a valid XLSX binary');
    }
}
