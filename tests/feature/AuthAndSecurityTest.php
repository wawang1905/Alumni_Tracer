<?php

namespace Tests\Feature;

use App\Models\UserAccountModel;
use App\Services\ExportSanitizer;
use App\Services\HighRiskDeleteService;
use CodeIgniter\Security\Exceptions\SecurityException;
use Config\Services;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\PostgresFeatureTestCase;

/**
 * Authentication hardening, CSRF enforcement, URL scheme sanitization,
 * and CSV/XLSX formula-injection neutralization tests.
 *
 * @internal
 */
final class AuthAndSecurityTest extends PostgresFeatureTestCase
{
    public function testZeroPlaintextPasswordRowsOnSignupAndCoordinatorCreation(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.sec@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        // 1. UserAccountModel::createFromSignup must always hash password (never store plaintext)
        $signupPlain = 'SecurePass2026!';
        $userModel = new UserAccountModel();
        $this->seedAlumni($collegeId, $deptId, [
            'alumni_id' => '20249901',
            'Email'     => null,
            'FirstName' => 'Elena',
            'LastName'  => 'Reyes',
        ]);
        $created = $userModel->createFromSignup([
            'first_name' => 'Elena',
            'last_name'  => 'Reyes',
            'role'       => 'alumni',
            'email'      => 'elena.reyes@ustp.edu.ph',
            'department' => 'BS Information Technology',
            'password'   => $signupPlain,
        ]);
        $this->assertTrue($created);

        $signupRow = $this->db->table('user_accounts')->where('Email', 'elena.reyes@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($signupRow);
        $storedSignupHash = (string) ($signupRow['Password'] ?? '');
        $this->assertNotSame($signupPlain, $storedSignupHash);
        $this->assertNotNull(password_get_info($storedSignupHash)['algo']);
        $this->assertTrue(password_verify($signupPlain, $storedSignupHash));

        // 2. StaffController::createCoordinator must never persist plaintext password
        $headAdminId = $this->seedUserAccount([
            'First_Name' => 'Head',
            'Last_Name'  => 'Admin',
            'Email'      => 'head.sec@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'     => $headAdminId,
            'email'  => 'head.sec@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        $coordPlain = 'CoordStrong99!';
        $coordRes = $this->callWithCsrf('POST', 'staff/coordinators/create', [
            'firstName' => 'Marco',
            'lastName'  => 'Santos',
            'email'     => 'marco.coord@ustp.edu.ph',
            'password'  => $coordPlain,
            'college'   => (string) $collegeId,
            'status'    => 'Active',
        ], $headSession);

        $this->assertSame(200, $this->statusOf($coordRes), $this->rawBodyOf($coordRes));
        $coordBody = $this->jsonOf($coordRes);
        $this->assertTrue($coordBody['success'] ?? false, 'createCoordinator failed: ' . $this->rawBodyOf($coordRes));
        $coordRow = $this->db->table('user_accounts')->where('Email', 'marco.coord@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($coordRow);
        $storedCoordHash = (string) ($coordRow['Password'] ?? '');
        $this->assertNotSame($coordPlain, $storedCoordHash);
        $this->assertNotNull(password_get_info($storedCoordHash)['algo']);
        $this->assertTrue(password_verify($coordPlain, $storedCoordHash));
    }

    public function testPassTheHashLoginAndHighRiskDeleteVerificationFail(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.pth@ustp.edu.ph');
        $realPassword = 'RealPassword123!';
        $storedHash = password_hash($realPassword, PASSWORD_BCRYPT);

        $userId = $this->seedUserAccount([
            'First_Name' => 'Head',
            'Last_Name'  => 'Admin',
            'Email'      => 'head.pth@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
            'Password'   => $storedHash,
            'status'     => 'Active',
        ]);

        // Supplying the raw bcrypt hash itself as password MUST fail login
        $pthLogin = $this->callFormWithCsrf('POST', 'auth/login', [
            'identifier' => 'head.pth@ustp.edu.ph',
            'password'   => $storedHash,
        ]);
        $this->assertContains($this->statusOf($pthLogin), [401, 403], 'Pass-the-hash login must be rejected');
        $body = $this->jsonOf($pthLogin);
        $this->assertFalse($body['success'] ?? true);

        // HighRiskDeleteService must also reject raw hash strings
        $deleteService = new HighRiskDeleteService();
        $authUser = [
            'id'    => $userId,
            'email' => 'head.pth@ustp.edu.ph',
            'role'  => 'head_admin',
        ];
        $pthGrant = $deleteService->verifyPasswordAndIssueGrant($authUser, $storedHash, 'colleges', '1', 'CITC');
        $this->assertFalse($pthGrant['ok'] ?? true, 'HighRiskDeleteService must reject pass-the-hash password');

        // Confirm real password succeeds on login
        $realLogin = $this->callFormWithCsrf('POST', 'auth/login', [
            'identifier' => 'head.pth@ustp.edu.ph',
            'password'   => $realPassword,
        ]);
        $this->assertSame(200, $this->statusOf($realLogin), $this->rawBodyOf($realLogin));
        $realBody = $this->jsonOf($realLogin);
        $this->assertTrue($realBody['success'] ?? false);
    }

    public function testCsrfFilterRejectsMissingAndInvalidTokens(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.csrf@ustp.edu.ph');
        $headId = $this->seedUserAccount([
            'Email'  => 'head.csrf@ustp.edu.ph',
            'Role'   => 'head_admin',
            'Campus' => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.csrf@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        // 1. Missing CSRF token must be rejected with SecurityException or 403
        $_COOKIE = [];
        Services::resetSingle('security');
        $missingRejected = false;
        try {
            $res = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->withSession($headSession)
                ->post('news/create', [
                    'title'   => 'No CSRF Post',
                    'content' => 'Should be rejected.',
                ]);
            $missingRejected = ($this->statusOf($res) === 403);
        } catch (SecurityException) {
            $missingRejected = true;
        }
        $this->assertTrue($missingRejected, 'POST without CSRF token must be rejected');

        // 2. Mismatched / forged CSRF token must be rejected
        $cookieToken = bin2hex(random_bytes(16));
        $_COOKIE['csrf_cookie_name'] = $cookieToken;
        service('superglobals')->setCookie('csrf_cookie_name', $cookieToken);
        Services::resetSingle('security');

        $invalidRejected = false;
        try {
            $res = $this->withHeaders([
                'X-CSRF-TOKEN'     => 'forged-invalid-token',
                'X-Requested-With' => 'XMLHttpRequest',
            ])
                ->withSession($headSession)
                ->post('news/create', [
                    'title'   => 'Forged CSRF Post',
                    'content' => 'Should be rejected.',
                ]);
            $invalidRejected = ($this->statusOf($res) === 403);
        } catch (SecurityException) {
            $invalidRejected = true;
        }
        $this->assertTrue($invalidRejected, 'POST with invalid CSRF token must be rejected');

        $this->assertSame(0, $this->db->table('news_posts')->countAllResults());
    }

    public function testProtectedPagesExposeCsrfMetaAndLogoutSucceedsWithIt(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.logout@ustp.edu.ph');
        $headId = $this->seedUserAccount([
            'Email'  => 'head.logout@ustp.edu.ph',
            'Role'   => 'head_admin',
            'Campus' => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.logout@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        // 1. Protected HTML page must inject <meta name="csrf-token"> and X-CSRF-TOKEN header
        $_COOKIE = [];
        Services::resetSingle('security');
        $pageRes = $this->withSession($headSession)->get('staff/Dashboard.html');
        $this->assertSame(200, $this->statusOf($pageRes));

        $headerToken = trim($pageRes->response()->getHeaderLine('X-CSRF-TOKEN'));
        $this->assertNotSame('', $headerToken, 'Protected HTML page must include X-CSRF-TOKEN response header');

        $html = $this->rawBodyOf($pageRes);
        $this->assertMatchesRegularExpression(
            '/<meta\s+name="csrf-token"\s+content="' . preg_quote($headerToken, '/') . '">/i',
            $html,
            'Protected HTML page must inject matching <meta name="csrf-token">'
        );

        // 2. POST auth/logout with that exact token + matching cookie succeeds and destroys session
        $_COOKIE['csrf_cookie_name'] = $headerToken;
        service('superglobals')->setCookie('csrf_cookie_name', $headerToken);
        Services::resetSingle('security');

        $logoutRes = $this->withHeaders([
            'X-CSRF-TOKEN'     => $headerToken,
            'X-Requested-With' => 'XMLHttpRequest',
        ])->withSession($headSession)->post('auth/logout');

        $this->assertSame(200, $this->statusOf($logoutRes), $this->rawBodyOf($logoutRes));
        $logoutJson = $this->jsonOf($logoutRes);
        $this->assertTrue($logoutJson['success'] ?? false);
        $this->assertFalse(session()->has('auth_user'), 'Session auth_user must be cleared after logout');
    }

    public function testNewsControllerRejectsJavascriptAndDataUrls(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.news@ustp.edu.ph');
        $headId = $this->seedUserAccount([
            'Email'  => 'head.news@ustp.edu.ph',
            'Role'   => 'head_admin',
            'Campus' => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.news@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        foreach (['javascript:alert(1)', 'JAVASCRIPT:void(0)', 'data:text/html,<script>alert(1)</script>'] as $badUrl) {
            $res = $this->callFormWithCsrf('POST', 'news/create', [
                'title'    => 'XSS Attempt',
                'content'  => 'Malicious link test',
                'link_url' => $badUrl,
            ], $headSession);
            $this->assertSame(422, $this->statusOf($res), "Expected 422 for link_url={$badUrl}");
        }
        $this->assertSame(0, $this->db->table('news_posts')->countAllResults());

        // Safe HTTPS link must succeed
        $okRes = $this->callFormWithCsrf('POST', 'news/create', [
            'title'    => 'Official Announcement',
            'content'  => 'Homecoming registration is open.',
            'link_url' => 'https://ustp.edu.ph/homecoming',
        ], $headSession);
        $this->assertSame(201, $this->statusOf($okRes), $this->rawBodyOf($okRes));
        $this->assertSame(1, $this->db->table('news_posts')->countAllResults());
    }

    public function testCsvAndXlsxExportsNeutralizeFormulaPrefixes(): void
    {
        // 1. Direct unit checks on ExportSanitizer
        $this->assertSame("'=CMD|' /C calc'!A0", ExportSanitizer::neutralizeFormula("=CMD|' /C calc'!A0"));
        $this->assertSame("'+2+3", ExportSanitizer::neutralizeFormula('+2+3'));
        $this->assertSame("'-10+2", ExportSanitizer::neutralizeFormula('-10+2'));
        $this->assertSame("'@SUM(1+1)", ExportSanitizer::neutralizeFormula('@SUM(1+1)'));
        $this->assertSame("'\t=1+1", ExportSanitizer::neutralizeFormula("\t=1+1"));
        $this->assertSame('Safe Alumni Name', ExportSanitizer::neutralizeFormula('Safe Alumni Name'));
        $this->assertSame('150.00', ExportSanitizer::neutralizeFormula('150.00'));

        // 2. End-to-end HTTP CSV export neutralization on activity/export and alumni/export
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.csv@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $headId = $this->seedUserAccount([
            'Email'  => 'head.csv@ustp.edu.ph',
            'Role'   => 'head_admin',
            'Campus' => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.csv@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        $this->seedAlumni($collegeId, $deptId, [
            'FirstName' => '=HYPERLINK("http://evil.test","Click")',
            'LastName'  => '+SUM(A1:A5)',
            'Email'     => 'formula.alumni@ustp.edu.ph',
        ]);

        $this->db->table('activities')->insert([
            'user_id'     => $headId,
            'user_type'   => 'staff',
            'user_role'   => 'head_admin',
            'campus_id'   => $campusId,
            'action'      => '=1+1',
            'category'    => 'security',
            'description' => '@IMPORTXML("http://evil.test")',
            'status'      => 'success',
        ]);

        $activityExport = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($headSession)
            ->get('activity/export');
        $this->assertSame(200, $this->statusOf($activityExport));
        $activityCsv = $this->rawBodyOf($activityExport);
        $this->assertStringContainsString("'=1+1", $activityCsv);
        $this->assertStringContainsString("'@IMPORTXML", $activityCsv);

        $alumniExport = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($headSession)
            ->get('alumni/export?graduationYear=2024');
        $this->assertSame(200, $this->statusOf($alumniExport), $this->rawBodyOf($alumniExport));
        $alumniXlsxBytes = $this->rawBodyOf($alumniExport);
        $this->assertStringStartsWith('PK', $alumniXlsxBytes, 'alumni/export must return a valid XLSX binary');

        $tmpXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'alumni_formula_test_' . bin2hex(random_bytes(4)) . '.xlsx';
        file_put_contents($tmpXlsx, $alumniXlsxBytes);
        try {
            $spreadsheet = IOFactory::load($tmpXlsx);
            $xlsxText = '';
            foreach ($spreadsheet->getAllSheets() as $sheet) {
                foreach ($sheet->toArray() as $row) {
                    $xlsxText .= ' ' . implode(' ', array_map(static fn ($v): string => (string) $v, $row));
                }
            }
            $this->assertStringContainsString("'=HYPERLINK", $xlsxText);
            $this->assertStringContainsString("'+SUM(A1:A5)", $xlsxText);
        } finally {
            @unlink($tmpXlsx);
        }
    }

    public function testHeadAdminCanCreateAndUpdateCoordinatorWithoutCollege(): void
    {
        $campusA = $this->seedCampus('New Campus Without Colleges', 'USTP-NEW', 'head.nocol@ustp.edu.ph');
        $campusB = $this->seedCampus('Other Campus', 'USTP-OTH', 'head.other@ustp.edu.ph');
        $otherCampusCollegeId = $this->seedCollege($campusB, 'Other Campus College', 'OCC');

        $headId = $this->seedUserAccount([
            'First_Name' => 'Head',
            'Last_Name'  => 'NoCollege',
            'Email'      => 'head.nocol@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusA,
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.nocol@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusA,
        ]);

        // 1. Create coordinator when campus has zero colleges yet
        $createRes = $this->callWithCsrf('POST', 'staff/coordinators/create', [
            'firstName' => 'Elena',
            'lastName'  => 'Reyes',
            'email'     => 'elena.unassigned@ustp.edu.ph',
            'password'  => 'CoordPass99!',
            'college'   => '',
            'status'    => 'Active',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($createRes), $this->rawBodyOf($createRes));
        $this->assertTrue($this->jsonOf($createRes)['success'] ?? false);

        $row = $this->db->table('user_accounts')->where('Email', 'elena.unassigned@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($row);
        $this->assertNull($row['College']);
        $this->assertSame($campusA, (int) $row['Campus']);

        // 2. Unassigned coordinator login still fails closed cleanly until a college is assigned
        $scope = (new \App\Services\AssignmentScopeService())->validateCoordinatorAssignment($row);
        $this->assertFalse($scope['valid'] ?? true);
        $this->assertSame('missing_college', $scope['code'] ?? '');

        // 3. Updating coordinator details while still unassigned succeeds
        $updateUnassignedRes = $this->callWithCsrf('POST', 'staff/coordinators/update', [
            'originalEmail' => 'elena.unassigned@ustp.edu.ph',
            'firstName'     => 'Elena',
            'lastName'      => 'Reyes-Cruz',
            'college'       => '',
            'status'        => 'Active',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($updateUnassignedRes), $this->rawBodyOf($updateUnassignedRes));
        $this->assertTrue($this->jsonOf($updateUnassignedRes)['success'] ?? false);

        // 4. Cross-campus college assignment is still rejected
        $crossCampusRes = $this->callWithCsrf('POST', 'staff/coordinators/update', [
            'originalEmail' => 'elena.unassigned@ustp.edu.ph',
            'firstName'     => 'Elena',
            'lastName'      => 'Reyes-Cruz',
            'college'       => (string) $otherCampusCollegeId,
            'status'        => 'Active',
        ], $headSession);
        $this->assertSame(403, $this->statusOf($crossCampusRes), $this->rawBodyOf($crossCampusRes));

        // 5. Once a college is added to Campus A, assigning it succeeds and validates scope
        $campusACollegeId = $this->seedCollege($campusA, 'College of Computing', 'COC');
        $assignRes = $this->callWithCsrf('POST', 'staff/coordinators/update', [
            'originalEmail' => 'elena.unassigned@ustp.edu.ph',
            'firstName'     => 'Elena',
            'lastName'      => 'Reyes-Cruz',
            'college'       => (string) $campusACollegeId,
            'status'        => 'Active',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($assignRes), $this->rawBodyOf($assignRes));
        $updatedRow = $this->db->table('user_accounts')->where('Email', 'elena.unassigned@ustp.edu.ph')->get()->getRowArray();
        $this->assertSame('College of Computing', $updatedRow['College']);

        $validScope = (new \App\Services\AssignmentScopeService())->validateCoordinatorAssignment($updatedRow);
        $this->assertTrue($validScope['valid'] ?? false);
        $this->assertSame($campusACollegeId, $validScope['college_id'] ?? 0);
    }

    public function testFirstLoginMandatoryPasswordChangeForHeadAdminAndCoordinator(): void
    {
        $campusId = $this->seedCampus('Claveria First Login', 'USTP-FL', 'dev.fl@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Engineering', 'COE');

        // 1. Developer creates a new Head Admin (auto-generated 1-word + digits password)
        $devId = $this->seedUserAccount([
            'First_Name' => 'Dev',
            'Last_Name'  => 'Root',
            'Email'      => 'dev.fl@ustp.edu.ph',
            'Role'       => 'developer',
        ]);
        $devSession = $this->authSession([
            'id'    => $devId,
            'email' => 'dev.fl@ustp.edu.ph',
            'role'  => 'developer',
        ]);

        $createHeadRes = $this->callWithCsrf('POST', 'developer/users', [
            'firstName' => 'Maria',
            'lastName'  => 'HeadAdmin',
            'email'     => 'maria.head@ustp.edu.ph',
            'role'      => 'head_admin',
            'campusId'  => $campusId,
            'status'    => 'Active',
        ], $devSession);
        $this->assertSame(200, $this->statusOf($createHeadRes), $this->rawBodyOf($createHeadRes));
        $createHeadBody = $this->jsonOf($createHeadRes);
        $tempHeadPwd = (string) ($createHeadBody['generatedPassword'] ?? '');
        $this->assertMatchesRegularExpression('/^[A-Z][a-z]+[0-9]{4}$/', $tempHeadPwd);

        $headRow = $this->db->table('user_accounts')->where('Email', 'maria.head@ustp.edu.ph')->get()->getRowArray();
        $this->assertTrue(\App\Models\UserAccountModel::requiresPasswordChange($headRow));

        // 2. First login returns must_change_password = true
        $headLogin1 = $this->callWithCsrf('POST', 'auth/login', [
            'identifier' => 'maria.head@ustp.edu.ph',
            'password'   => $tempHeadPwd,
        ]);
        $this->assertSame(200, $this->statusOf($headLogin1), $this->rawBodyOf($headLogin1));
        $headLogin1Body = $this->jsonOf($headLogin1);
        $this->assertTrue($headLogin1Body['must_change_password'] ?? false);

        $pendingHeadSession = $this->authSession([
            'id'                   => $headRow['id'],
            'email'                => 'maria.head@ustp.edu.ph',
            'role'                 => 'head_admin',
            'campus'               => (string) $campusId,
            'must_change_password' => true,
        ]);

        // 3. Protected Staff API is blocked until password change is completed
        $blockedStaffRes = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($pendingHeadSession)
            ->get('staff/coordinators');
        $this->assertSame(403, $this->statusOf($blockedStaffRes), $this->rawBodyOf($blockedStaffRes));
        $this->assertTrue($this->jsonOf($blockedStaffRes)['must_change_password'] ?? false);

        // 4. Reusing the temporary password is rejected
        $samePwdRes = $this->callWithCsrf('POST', 'auth/first-login-password', [
            'new_password'     => $tempHeadPwd,
            'confirm_password' => $tempHeadPwd,
        ], $pendingHeadSession);
        $this->assertSame(422, $this->statusOf($samePwdRes), $this->rawBodyOf($samePwdRes));

        // 5. Setting a new personal password succeeds and clears must_change_password
        $newHeadPwd = 'MyPersonalPass2026';
        $changeHeadRes = $this->callWithCsrf('POST', 'auth/first-login-password', [
            'new_password'     => $newHeadPwd,
            'confirm_password' => $newHeadPwd,
        ], $pendingHeadSession);
        $this->assertSame(200, $this->statusOf($changeHeadRes), $this->rawBodyOf($changeHeadRes));
        $this->assertTrue($this->jsonOf($changeHeadRes)['success'] ?? false);

        $headRowAfter = $this->db->table('user_accounts')->where('Email', 'maria.head@ustp.edu.ph')->get()->getRowArray();
        $this->assertFalse(\App\Models\UserAccountModel::requiresPasswordChange($headRowAfter));
        $this->assertTrue(password_verify($newHeadPwd, (string) $headRowAfter['Password']));

        // Second login no longer prompts for password change
        $headLogin2 = $this->callWithCsrf('POST', 'auth/login', [
            'identifier' => 'maria.head@ustp.edu.ph',
            'password'   => $newHeadPwd,
        ]);
        $this->assertSame(200, $this->statusOf($headLogin2), $this->rawBodyOf($headLogin2));
        $this->assertFalse($this->jsonOf($headLogin2)['must_change_password'] ?? true);

        // 6. Head Admin creates a Coordinator -> Coordinator also gets must_change_password = true
        $activeHeadSession = $this->authSession([
            'id'                   => $headRow['id'],
            'email'                => 'maria.head@ustp.edu.ph',
            'role'                 => 'head_admin',
            'campus'               => (string) $campusId,
            'must_change_password' => false,
        ]);
        $coordTempPwd = 'Claveria4821';
        $createCoordRes = $this->callWithCsrf('POST', 'staff/coordinators/create', [
            'firstName' => 'Carlo',
            'lastName'  => 'Coord',
            'email'     => 'carlo.coord@ustp.edu.ph',
            'password'  => $coordTempPwd,
            'college'   => (string) $collegeId,
            'status'    => 'Active',
        ], $activeHeadSession);
        $this->assertSame(200, $this->statusOf($createCoordRes), $this->rawBodyOf($createCoordRes));

        $coordRow = $this->db->table('user_accounts')->where('Email', 'carlo.coord@ustp.edu.ph')->get()->getRowArray();
        $this->assertTrue(\App\Models\UserAccountModel::requiresPasswordChange($coordRow));

        $coordLogin1 = $this->callWithCsrf('POST', 'auth/login', [
            'identifier' => 'carlo.coord@ustp.edu.ph',
            'password'   => $coordTempPwd,
        ]);
        $this->assertSame(200, $this->statusOf($coordLogin1), $this->rawBodyOf($coordLogin1));
        $this->assertTrue($this->jsonOf($coordLogin1)['must_change_password'] ?? false);

        $pendingCoordSession = $this->authSession([
            'id'                   => $coordRow['id'],
            'email'                => 'carlo.coord@ustp.edu.ph',
            'role'                 => 'coordinator',
            'campus'               => (string) $campusId,
            'college'              => 'College of Engineering',
            'college_id'           => $collegeId,
            'must_change_password' => true,
        ]);

        // Coordinator portal endpoint is blocked while pending
        $blockedCoordRes = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($pendingCoordSession)
            ->get('coordinator/dashboard-data');
        $this->assertSame(403, $this->statusOf($blockedCoordRes), $this->rawBodyOf($blockedCoordRes));
        $this->assertTrue($this->jsonOf($blockedCoordRes)['must_change_password'] ?? false);

        // Coordinator completes first-login password change
        $newCoordPwd = 'CoordNewSecret2026';
        $changeCoordRes = $this->callWithCsrf('POST', 'auth/first-login-password', [
            'new_password'     => $newCoordPwd,
            'confirm_password' => $newCoordPwd,
        ], $pendingCoordSession);
        $this->assertSame(200, $this->statusOf($changeCoordRes), $this->rawBodyOf($changeCoordRes));
        $coordRowAfter = $this->db->table('user_accounts')->where('Email', 'carlo.coord@ustp.edu.ph')->get()->getRowArray();
        $this->assertFalse(\App\Models\UserAccountModel::requiresPasswordChange($coordRowAfter));

        // Second Coordinator login proceeds normally without prompt
        $coordLogin2 = $this->callWithCsrf('POST', 'auth/login', [
            'identifier' => 'carlo.coord@ustp.edu.ph',
            'password'   => $newCoordPwd,
        ]);
        $this->assertSame(200, $this->statusOf($coordLogin2), $this->rawBodyOf($coordLogin2));
        $this->assertFalse($this->jsonOf($coordLogin2)['must_change_password'] ?? true);
    }
}
