<?php

namespace Tests\Feature;

use Tests\Support\PostgresFeatureTestCase;

/**
 * RBAC, BOLA, and IDOR security tests against an isolated PostgreSQL schema.
 *
 * @internal
 */
final class RbacBolaIdorTest extends PostgresFeatureTestCase
{
    public function testAlumniReceives403OnActivityAndSurveyAdminEndpoints(): void
    {
        $campusId = $this->seedCampus('Claveria');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $alumniEmail = 'alumnus.one@ustp.edu.ph';
        $otherEmail  = 'alumnus.two@ustp.edu.ph';
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20240001', 'Email' => $alumniEmail]);
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20240002', 'Email' => $otherEmail]);

        $alumniUserId = $this->seedUserAccount([
            'Email'      => $alumniEmail,
            'Role'       => 'alumni',
            'Campus'     => $campusId,
            'College'    => 'College of Information Technology',
            'account_id' => '20240001',
        ]);

        $survey = $this->seedSurveyWithEmploymentQuestion($campusId);
        $otherResponseId = $this->seedResponse(
            $survey['survey_id'],
            $survey['question_id'],
            $survey['choices']['Employed'],
            $otherEmail
        );

        $alumniSession = $this->authSession([
            'id'         => $alumniUserId,
            'email'      => $alumniEmail,
            'role'       => 'alumni',
            'campus'     => (string) $campusId,
            'account_id' => '20240001',
        ]);

        // Activity endpoints must all deny Alumni with 403
        foreach (['activity/recent', 'activity/stats', 'activity/list', 'activity/export'] as $path) {
            $res = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->withSession($alumniSession)
                ->get($path);
            $this->assertSame(403, $this->statusOf($res), "Expected 403 for alumni GET {$path}");
        }

        $postActivity = $this->callWithCsrf('POST', 'activity/log', [
            'action'    => 'Spoofed Action',
            'category'  => 'security',
            'user_type' => 'developer',
        ], $alumniSession);
        $this->assertSame(403, $this->statusOf($postActivity), 'Expected 403 for alumni POST activity/log');

        // Survey response listing, other user's response detail, statistics, and batch statistics must deny Alumni with 403
        $surveyAdminPaths = [
            "surveys/{$survey['survey_id']}/responses",
            "surveys/responses/{$otherResponseId}",
            "surveys/{$survey['survey_id']}/statistics",
            "surveys/{$survey['survey_id']}/batch-statistics",
        ];

        foreach ($surveyAdminPaths as $path) {
            $res = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->withSession($alumniSession)
                ->get($path);
            $this->assertSame(403, $this->statusOf($res), "Expected 403 for alumni GET {$path}");
        }
    }

    public function testCoordinatorReceives403OnCrossCollegePaymentAndSettingStatusVerified(): void
    {
        $campusId = $this->seedCampus('Claveria');
        $citcId   = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $ceaId    = $this->seedCollege($campusId, 'College of Engineering and Architecture', 'CEA');
        $purposeId = $this->seedPaymentPurpose('alumni_id', 'Alumni ID Fee', 150.0);

        $coordEmail = 'coord.citc@ustp.edu.ph';
        $coordUserId = $this->seedUserAccount([
            'First_Name' => 'Carla',
            'Last_Name'  => 'Coord',
            'Email'      => $coordEmail,
            'Role'       => 'coordinator',
            'Campus'     => $campusId,
            'College'    => 'College of Information Technology',
        ]);
        $this->seedStaff($campusId, [
            'College_ID' => $citcId,
            'First_Name' => 'Carla',
            'Last_Name'  => 'Coord',
            'Email'      => $coordEmail,
            'Role'       => 'Coordinator',
        ]);

        $ownCollegePaymentId = $this->seedPayment($purposeId, [
            'campus_id'  => $campusId,
            'college_id' => $citcId,
            'status'     => 'pending',
        ]);
        $otherCollegePaymentId = $this->seedPayment($purposeId, [
            'campus_id'  => $campusId,
            'college_id' => $ceaId,
            'status'     => 'pending',
        ]);

        $coordSession = $this->authSession([
            'id'      => $coordUserId,
            'email'   => $coordEmail,
            'role'    => 'coordinator',
            'campus'  => (string) $campusId,
            'college' => 'College of Information Technology',
        ]);

        // Cross-college payment modification must be denied with 403
        $crossCollegeRes = $this->callWithCsrf('POST', 'staff/payments/update', [
            'payment_id' => $otherCollegePaymentId,
            'notes'      => 'Unauthorized cross-college edit',
        ], $coordSession);
        $this->assertSame(403, $this->statusOf($crossCollegeRes));

        // Attempting to self-verify own college payment via updatePayment must be denied with 403
        $verifyViaUpdateRes = $this->callWithCsrf('POST', 'staff/payments/update', [
            'payment_id' => $ownCollegePaymentId,
            'status'     => 'verified',
        ], $coordSession);
        $this->assertSame(403, $this->statusOf($verifyViaUpdateRes));

        // Attempting to call updatePaymentStatus as coordinator must also be denied with 403
        $verifyStatusRes = $this->callWithCsrf('POST', 'staff/payments/update-status', [
            'payment_id' => $ownCollegePaymentId,
            'status'     => 'verified',
        ], $coordSession);
        $this->assertSame(403, $this->statusOf($verifyStatusRes));

        // Confirm DB status remained 'pending'
        $row = $this->db->table('payments')->where('id', $ownCollegePaymentId)->get()->getRowArray();
        $this->assertSame('pending', $row['status'] ?? null);
    }

    public function testHeadAdminReceives403OnPrivilegeEscalationAndCrossCampusMutations(): void
    {
        $campusA = $this->seedCampus('Claveria', 'USTP-C', 'head.claveria@ustp.edu.ph');
        $campusB = $this->seedCampus('CDO', 'USTP-CDO', 'head.cdo@ustp.edu.ph');
        $collegeA = $this->seedCollege($campusA, 'College of Information Technology', 'CITC');
        $collegeB = $this->seedCollege($campusB, 'College of Engineering', 'CEA');
        $purposeId = $this->seedPaymentPurpose('alumni_id', 'Alumni ID Fee', 150.0);

        $headAdminEmail = 'head.claveria@ustp.edu.ph';
        $headAdminId = $this->seedUserAccount([
            'First_Name' => 'Hannah',
            'Last_Name'  => 'Head',
            'Email'      => $headAdminEmail,
            'Role'       => 'head_admin',
            'Campus'     => $campusA,
        ]);

        $developerEmail = 'dev.master@ustp.edu.ph';
        $this->seedUserAccount([
            'First_Name' => 'Dev',
            'Last_Name'  => 'Owner',
            'Email'      => $developerEmail,
            'Role'       => 'developer',
            'Campus'     => null,
        ]);

        $crossCampusUserEmail = 'alumni.cdo@ustp.edu.ph';
        $this->seedUserAccount([
            'First_Name' => 'Other',
            'Last_Name'  => 'CampusUser',
            'Email'      => $crossCampusUserEmail,
            'Role'       => 'alumni',
            'Campus'     => $campusB,
        ]);

        $crossCampusEventId = $this->seedEvent($campusB, [
            'Name' => 'CDO Campus Gala',
        ]);

        $crossCampusPaymentId = $this->seedPayment($purposeId, [
            'campus_id'  => $campusB,
            'college_id' => $collegeB,
            'status'     => 'pending',
        ]);

        $headAdminSession = $this->authSession([
            'id'     => $headAdminId,
            'email'  => $headAdminEmail,
            'role'   => 'head_admin',
            'campus' => (string) $campusA,
        ]);

        // 1. Reassigning a Developer account must be rejected with 403
        $reassignDev = $this->callWithCsrf('POST', 'staff/coordinators/assign', [
            'email'   => $developerEmail,
            'college' => (string) $collegeA,
        ], $headAdminSession);
        $this->assertSame(403, $this->statusOf($reassignDev));

        $devRow = $this->db->table('user_accounts')->where('Email', $developerEmail)->get()->getRowArray();
        $this->assertSame('developer', strtolower((string) ($devRow['Role'] ?? '')));

        // 2. Reassigning a cross-campus account must be rejected with 403
        $reassignCrossCampus = $this->callWithCsrf('POST', 'staff/coordinators/assign', [
            'email'   => $crossCampusUserEmail,
            'college' => (string) $collegeA,
        ], $headAdminSession);
        $this->assertSame(403, $this->statusOf($reassignCrossCampus));

        // 3. Editing a cross-campus event must be rejected with 403
        $editCrossEvent = $this->callWithCsrf('PUT', "events/update/{$crossCampusEventId}", [
            'name'     => 'Hijacked Event Name',
            'date'     => date('Y-m-d', strtotime('+15 days')),
            'time'     => '10:00',
            'time_end' => '12:00',
            'location' => 'Claveria Hall',
            'status'   => 'upcoming',
        ], $headAdminSession);
        $this->assertSame(403, $this->statusOf($editCrossEvent));

        // 4. Editing a cross-campus payment must be rejected with 403
        $editCrossPayment = $this->callWithCsrf('POST', 'staff/payments/update', [
            'payment_id' => $crossCampusPaymentId,
            'notes'      => 'Cross-campus tamper',
        ], $headAdminSession);
        $this->assertSame(403, $this->statusOf($editCrossPayment));

        // 5. Updating status of a cross-campus payment must be rejected with 403
        $verifyCrossPayment = $this->callWithCsrf('POST', 'staff/payments/update-status', [
            'payment_id' => $crossCampusPaymentId,
            'status'     => 'verified',
        ], $headAdminSession);
        $this->assertSame(403, $this->statusOf($verifyCrossPayment));

        // 6. Reassigning a NULL-campus alumni account must also be rejected with 403
        $nullCampusAlumniEmail = 'null.campus.alumni@ustp.edu.ph';
        $this->seedUserAccount([
            'First_Name' => 'Null',
            'Last_Name'  => 'Alumni',
            'Email'      => $nullCampusAlumniEmail,
            'Role'       => 'alumni',
            'Campus'     => null,
        ]);
        $reassignNullAlumni = $this->callWithCsrf('POST', 'staff/coordinators/assign', [
            'email'   => $nullCampusAlumniEmail,
            'college' => (string) $collegeA,
        ], $headAdminSession);
        $this->assertSame(403, $this->statusOf($reassignNullAlumni));

        // 7. StaffDashboard upcomingEvents count must exclude cross-campus events
        $this->seedEvent($campusA, ['Name' => 'Claveria Campus Event']);
        $dashRes = $this->withSession($headAdminSession)->get('staff/getDashboardData');
        $this->assertSame(200, $this->statusOf($dashRes), $this->rawBodyOf($dashRes));
        $dashJson = $this->jsonOf($dashRes);
        $this->assertSame(1, (int) ($dashJson['upcomingEvents'] ?? -1), 'Head Admin dashboard upcomingEvents must count only own campus events');

        // 8. GET staff/payments-data must succeed (no GROUP BY crash) and scope stats strictly to Campus A
        $this->seedPayment($purposeId, [
            'campus_id'  => $campusA,
            'college_id' => $collegeA,
            'amount'     => 250.00,
            'status'     => 'verified',
        ]);
        $payRes = $this->withSession($headAdminSession)->get('staff/payments-data');
        $this->assertSame(200, $this->statusOf($payRes), $this->rawBodyOf($payRes));
        $payJson = $this->jsonOf($payRes);
        $this->assertTrue($payJson['success'] ?? false);
        $this->assertEquals(250.0, (float) ($payJson['statistics']['total_revenue'] ?? 0));
        $this->assertSame(1, (int) ($payJson['statistics']['verified_count'] ?? 0));
        $this->assertSame(0, (int) ($payJson['statistics']['pending_count'] ?? -1), 'Campus B pending payment must not leak into Campus A payment statistics');
    }
}
