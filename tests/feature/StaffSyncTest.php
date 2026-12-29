<?php

namespace Tests\Feature;

use App\Services\StaffSyncService;
use Tests\Support\PostgresFeatureTestCase;

/**
 * Verifies automatic synchronization between `user_accounts` and `staffs`
 * across DeveloperController, StaffController, SurveyController, and backfill.
 *
 * @internal
 */
final class StaffSyncTest extends PostgresFeatureTestCase
{
    public function testDeveloperHeadAdminLifecycleSyncsStaffsTable(): void
    {
        $campusA = $this->seedCampus('Claveria', 'USTP-C');
        $campusB = $this->seedCampus('Jasaan', 'USTP-J');

        $devId = $this->seedUserAccount([
            'First_Name' => 'System',
            'Last_Name'  => 'Developer',
            'Email'      => 'dev.sync@ustp.edu.ph',
            'Role'       => 'developer',
            'Campus'     => null,
        ]);
        $devSession = $this->authSession([
            'id'    => $devId,
            'email' => 'dev.sync@ustp.edu.ph',
            'role'  => 'developer',
        ]);

        // 1. Create Head Admin assigned to Campus A -> creates matching public.staffs row
        $createRes = $this->callWithCsrf('POST', 'developer/users', [
            'firstName' => 'elena',
            'lastName'  => 'reyes',
            'email'     => 'head.elena@ustp.edu.ph',
            'role'      => 'head_admin',
            'campusId'  => $campusA,
        ], $devSession);
        $this->assertSame(200, $this->statusOf($createRes), $this->rawBodyOf($createRes));

        $staffRow = $this->db->table('staffs')->where('LOWER("Email")', 'head.elena@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($staffRow, 'Creating a campus-assigned Head Admin must insert a row into staffs.');
        $originalStaffId = (int) $staffRow['Staff_ID'];
        $this->assertSame($campusA, (int) $staffRow['Campus_ID']);
        $this->assertSame('Head Admin', $staffRow['Role']);
        $this->assertSame('Alumni Affairs Head', $staffRow['Position']);
        $this->assertSame('Active', $staffRow['Status']);
        $this->assertSame('Elena', $staffRow['First_Name']);
        $this->assertSame('Reyes', $staffRow['Last_Name']);

        // 2. Update Head Admin: rename email, reassign to Campus B, and Lock status -> updates same Staff_ID in place
        $updateRes = $this->callWithCsrf('POST', 'developer/users', [
            'existingEmail' => 'head.elena@ustp.edu.ph',
            'firstName'     => 'Elena Maria',
            'lastName'      => 'Reyes-Cruz',
            'email'         => 'head.elena.new@ustp.edu.ph',
            'role'          => 'head_admin',
            'campusId'      => $campusB,
            'status'        => 'Locked',
        ], $devSession);
        $this->assertSame(200, $this->statusOf($updateRes), $this->rawBodyOf($updateRes));

        $oldRow = $this->db->table('staffs')->where('LOWER("Email")', 'head.elena@ustp.edu.ph')->get()->getRowArray();
        $this->assertNull($oldRow, 'Old email should no longer have a separate staffs row after rename.');

        $renamedRow = $this->db->table('staffs')->where('LOWER("Email")', 'head.elena.new@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($renamedRow);
        $this->assertSame($originalStaffId, (int) $renamedRow['Staff_ID'], 'Renaming Head Admin email must preserve Staff_ID.');
        $this->assertSame($campusB, (int) $renamedRow['Campus_ID']);
        $this->assertSame('Inactive', $renamedRow['Status']);
        $this->assertSame('Elena Maria', $renamedRow['First_Name']);
        $this->assertSame('Reyes-Cruz', $renamedRow['Last_Name']);

        // 3. Delete Head Admin -> removes staffs row cleanly
        session()->set('auth_user', $devSession['auth_user']);
        $appConfig = new \Config\App();
        $uri = new \CodeIgniter\HTTP\SiteURI($appConfig, 'developer/users');
        $req = new \CodeIgniter\HTTP\IncomingRequest($appConfig, $uri, null, new \CodeIgniter\HTTP\UserAgent());
        $req->setMethod('DELETE');
        $delCtrl = new \App\Controllers\DeveloperController();
        $delCtrl->initController($req, \Config\Services::response(null, false), \Config\Services::logger());
        $deleteRes = $delCtrl->deleteUser(rawurlencode('head.elena.new@ustp.edu.ph'));
        $this->assertSame(200, $this->statusOf($deleteRes), $this->rawBodyOf($deleteRes));
        $afterDelete = $this->db->table('staffs')->where('LOWER("Email")', 'head.elena.new@ustp.edu.ph')->get()->getRowArray();
        $this->assertNull($afterDelete, 'Deleting Head Admin without reviews must remove staffs row.');
    }

    public function testCoordinatorLifecycleAndCollegeListingDeduplicationSyncStaffsTable(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.coord.sync@ustp.edu.ph');
        $collegeA = $this->seedCollege($campusId, 'College of Engineering', 'COE');
        $collegeB = $this->seedCollege($campusId, 'College of Agriculture', 'COA');

        $headId = $this->seedUserAccount([
            'First_Name' => 'Joshua',
            'Last_Name'  => 'Admin',
            'Email'      => 'head.coord.sync@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
            'Password'   => password_hash('HeadAdmin123!', PASSWORD_DEFAULT),
        ]);
        $headSession = $this->authSession([
            'id'         => $headId,
            'first_name' => 'Joshua',
            'last_name'  => 'Admin',
            'name'       => 'Joshua Admin',
            'email'      => 'head.coord.sync@ustp.edu.ph',
            'role'       => 'head_admin',
            'campus'     => (string) $campusId,
        ]);

        // 1. Create Coordinator assigned to College A
        $createRes = $this->callWithCsrf('POST', 'staff/coordinators/create', [
            'firstName'  => 'carlo',
            'middleName' => 'santos',
            'lastName'   => 'bautista',
            'suffix'     => 'jr',
            'email'      => 'coord.carlo@ustp.edu.ph',
            'password'   => 'StrongCoord123!',
            'college'    => (string) $collegeA,
            'status'     => 'Active',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($createRes), $this->rawBodyOf($createRes));

        $staffRow = $this->db->table('staffs')->where('LOWER("Email")', 'coord.carlo@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($staffRow, 'Creating a coordinator must insert a row into staffs.');
        $this->assertSame($campusId, (int) $staffRow['Campus_ID']);
        $this->assertSame($collegeA, (int) $staffRow['College_ID']);
        $this->assertSame('Coordinator', $staffRow['Role']);
        $this->assertSame('Carlo', $staffRow['First_Name']);
        $this->assertSame('Santos', $staffRow['Middle_Name']);
        $this->assertSame('Bautista', $staffRow['Last_Name']);
        $this->assertSame('Jr.', $staffRow['Suffix']);
        $this->assertSame('Active', $staffRow['Status']);

        // 2. Colleges listing deduplicates staffs + user_accounts so coordinator appears exactly once
        $collegesRes = $this->withSession($headSession)->get('staff/colleges-data');
        $this->assertSame(200, $this->statusOf($collegesRes), $this->rawBodyOf($collegesRes));
        $collegesJson = $this->jsonOf($collegesRes);
        $coe = null;
        foreach (($collegesJson['colleges'] ?? []) as $col) {
            if ((int) ($col['college_id'] ?? 0) === $collegeA) {
                $coe = $col;
                break;
            }
        }
        $this->assertIsArray($coe);
        $this->assertCount(1, $coe['coordinators'] ?? [], 'Coordinator must appear once (deduplicated between staffs and user_accounts).');

        // 3. Reassign Coordinator to College B via assignCoordinator()
        $assignRes = $this->callWithCsrf('POST', 'staff/coordinators/assign', [
            'email'   => 'coord.carlo@ustp.edu.ph',
            'college' => (string) $collegeB,
        ], $headSession);
        $this->assertSame(200, $this->statusOf($assignRes), $this->rawBodyOf($assignRes));
        $afterAssign = $this->db->table('staffs')->where('LOWER("Email")', 'coord.carlo@ustp.edu.ph')->get()->getRowArray();
        $this->assertSame($collegeB, (int) ($afterAssign['College_ID'] ?? 0));

        // 4. Toggle Coordinator status -> Inactive and back to Active
        $deactRes = $this->callWithCsrf('POST', 'staff/coordinators/status', [
            'email'  => 'coord.carlo@ustp.edu.ph',
            'status' => 'Inactive',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($deactRes), $this->rawBodyOf($deactRes));
        $afterDeact = $this->db->table('staffs')->where('LOWER("Email")', 'coord.carlo@ustp.edu.ph')->get()->getRowArray();
        $this->assertSame('Inactive', $afterDeact['Status'] ?? null);

        $actRes = $this->callWithCsrf('POST', 'staff/coordinators/status', [
            'email'  => 'coord.carlo@ustp.edu.ph',
            'status' => 'Active',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($actRes), $this->rawBodyOf($actRes));
        $afterAct = $this->db->table('staffs')->where('LOWER("Email")', 'coord.carlo@ustp.edu.ph')->get()->getRowArray();
        $this->assertSame('Active', $afterAct['Status'] ?? null);

        // 5. Update Coordinator (unassign college) -> clears College_ID in staffs
        $updRes = $this->callWithCsrf('POST', 'staff/coordinators/update', [
            'originalEmail' => 'coord.carlo@ustp.edu.ph',
            'firstName'     => 'Carlo',
            'middleName'    => 'Santos',
            'lastName'      => 'Bautista',
            'suffix'        => 'Jr.',
            'college'       => '',
            'status'        => 'Active',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($updRes), $this->rawBodyOf($updRes));
        $afterUnassign = $this->db->table('staffs')->where('LOWER("Email")', 'coord.carlo@ustp.edu.ph')->get()->getRowArray();
        $this->assertNull($afterUnassign['College_ID']);
    }

    public function testSurveyReviewPreservesRealHeadAdminRoleAndDeactivatesInsteadOfViolatingFkOnDelete(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.rev@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Computing', 'CC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BSIT', 'BSIT');

        // Seed Head Admin ONLY in user_accounts (not in staffs yet) to verify lazy reviewer creation uses Head Admin role
        $headId = $this->seedUserAccount([
            'First_Name' => 'Head',
            'Last_Name'  => 'Reviewer',
            'Email'      => 'head.rev@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'         => $headId,
            'first_name' => 'Head',
            'last_name'  => 'Reviewer',
            'name'       => 'Head Reviewer',
            'email'      => 'head.rev@ustp.edu.ph',
            'role'       => 'head_admin',
            'campus'     => (string) $campusId,
        ]);

        $this->seedAlumni($collegeId, $deptId, [
            'alumni_id' => '20250001',
            'Email'     => 'grad.rev@ustp.edu.ph',
        ]);
        $survey = $this->seedSurveyWithEmploymentQuestion($campusId, ['survey_state' => 'posted']);
        $responseId = $this->seedResponse($survey['survey_id'], $survey['question_id'], $survey['choices']['Employed'], 'grad.rev@ustp.edu.ph');

        $reviewRes = $this->callWithCsrf('POST', "surveys/responses/{$responseId}/review", [
            'review_status'  => 'approved',
            'review_comment' => 'Verified.',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($reviewRes), $this->rawBodyOf($reviewRes));

        $headStaff = $this->db->table('staffs')->where('LOWER("Email")', 'head.rev@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($headStaff);
        $this->assertSame('Head Admin', $headStaff['Role'], 'Survey review fallback must record Head Admin role, not Coordinator.');

        // Attempting to remove this staff row when response_reviews references it must deactivate instead of failing FK
        (new StaffSyncService())->removeOrDeactivateByEmail('head.rev@ustp.edu.ph');
        $preserved = $this->db->table('staffs')->where('Staff_ID', (int) $headStaff['Staff_ID'])->get()->getRowArray();
        $this->assertIsArray($preserved, 'Staff row referenced by response_reviews must be preserved.');
        $this->assertSame('Inactive', $preserved['Status']);
        $this->assertNull($preserved['College_ID']);
        $this->assertNull($preserved['Department_ID']);
    }

    public function testBackfillFromUserAccountsIsIdempotentAndSkipsAlumniAndCampuslessDeveloper(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.bf@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Science', 'CSM');

        $this->seedUserAccount(['Email' => 'dev.bf@ustp.edu.ph', 'Role' => 'developer', 'Campus' => null]);
        $this->seedUserAccount(['Email' => 'head.bf@ustp.edu.ph', 'Role' => 'head_admin', 'Campus' => $campusId, 'First_Name' => 'Anna', 'Last_Name' => 'Head']);
        $this->seedUserAccount(['Email' => 'coord.bf@ustp.edu.ph', 'Role' => 'coordinator', 'Campus' => $campusId, 'College' => 'College of Science', 'First_Name' => 'Ben', 'Last_Name' => 'Coord']);
        $this->seedUserAccount(['Email' => 'alum.bf@ustp.edu.ph', 'Role' => 'alumni', 'Campus' => $campusId]);

        $svc = new StaffSyncService();
        $run1 = $svc->backfillFromUserAccounts();
        $this->assertSame(2, $run1['synced']);
        $this->assertSame(1, $run1['skipped']);

        $run2 = $svc->backfillFromUserAccounts();
        $this->assertSame(2, $run2['synced']);
        $this->assertSame(2, (int) $this->db->table('staffs')->countAllResults(), 'Repeated backfill must not duplicate staffs rows.');

        $coordStaff = $this->db->table('staffs')->where('LOWER("Email")', 'coord.bf@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($coordStaff);
        $this->assertSame($collegeId, (int) ($coordStaff['College_ID'] ?? 0));
        $this->assertSame('Coordinator', $coordStaff['Role']);
    }
}
