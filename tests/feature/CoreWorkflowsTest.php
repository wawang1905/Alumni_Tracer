<?php

namespace Tests\Feature;

use App\Controllers\SurveyController;
use App\Models\AlumniModel;
use App\Services\AlumniInactivityService;
use App\Services\AnalyticsService;
use CodeIgniter\HTTP\Files\FileCollection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use Config\App as AppConfig;
use Config\Services;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\HTTP\TestUploadedFile;
use Tests\Support\PostgresFeatureTestCase;

/**
 * Core functional workflow and analytics parity tests backed by PostgreSQL.
 *
 * @internal
 */
final class CoreWorkflowsTest extends PostgresFeatureTestCase
{
    /** @var list<string> */
    private array $tempFilesToCleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFilesToCleanup as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempFilesToCleanup = [];

        // Clean any test employment_proof files written during this test
        $proofDir = rtrim(WRITEPATH, '\\/') . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'employment_proof';
        if (is_dir($proofDir)) {
            foreach (glob($proofDir . DIRECTORY_SEPARATOR . 'emp_proof_*') ?: [] as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
        }

        parent::tearDown();
    }

    public function testEventUpdateSucceeds(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.events@ustp.edu.ph');
        $headId = $this->seedUserAccount([
            'First_Name' => 'Elena',
            'Last_Name'  => 'Events',
            'Email'      => 'head.events@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);
        $eventId = $this->seedEvent($campusId, [
            'Name'      => 'Original Homecoming',
            'Date'      => date('Y-m-d', strtotime('+20 days')),
            'time'      => '09:00:00',
            'time_end'  => '11:00:00',
            'Location'  => 'Old Gym',
            'Status'    => 'upcoming',
            'posted_by' => $headId,
        ]);

        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.events@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        $newDate = date('Y-m-d', strtotime('+25 days'));
        $res = $this->callWithCsrf('PUT', "events/update/{$eventId}", [
            'name'              => 'Updated Annual Homecoming',
            'date'              => $newDate,
            'time'              => '13:00',
            'time_end'          => '17:00',
            'location'          => 'New Performing Arts Hall',
            'status'            => 'upcoming',
            'short_description' => 'Updated program schedule.',
        ], $headSession);

        $this->assertSame(200, $this->statusOf($res), $this->rawBodyOf($res));
        $body = $this->jsonOf($res);
        $this->assertTrue($body['success'] ?? false);

        $row = $this->db->table('events')->where('id', $eventId)->get()->getRowArray();
        $this->assertSame('Updated Annual Homecoming', $row['Name'] ?? null);
        $this->assertSame('New Performing Arts Hall', $row['Location'] ?? null);
        $this->assertSame($newDate, $row['Date'] ?? null);
        $this->assertStringStartsWith('13:00', (string) ($row['time'] ?? ''));
        $this->assertStringStartsWith('17:00', (string) ($row['time_end'] ?? ''));
    }

    public function testSurveyDraftBlockingMultiBatchSubmissionAndGetQuestionById(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.survey@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $headId = $this->seedUserAccount([
            'Email'  => 'head.survey@ustp.edu.ph',
            'Role'   => 'head_admin',
            'Campus' => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.survey@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        $alumniEmail = 'batch.alumnus@ustp.edu.ph';
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20241001', 'Email' => $alumniEmail]);
        $alumniUserId = $this->seedUserAccount([
            'Email'      => $alumniEmail,
            'Role'       => 'alumni',
            'Campus'     => $campusId,
            'account_id' => '20241001',
        ]);
        $alumniSession = $this->authSession([
            'id'         => $alumniUserId,
            'email'      => $alumniEmail,
            'role'       => 'alumni',
            'campus'     => (string) $campusId,
            'account_id' => '20241001',
        ]);

        // Seed survey initially as DRAFT ('not posted')
        $survey = $this->seedSurveyWithEmploymentQuestion($campusId, [
            'survey_state'             => 'not posted',
            'status'                   => 'open',
            'allow_multiple_responses' => false,
            'current_batch'            => 1,
        ]);
        $surveyId = $survey['survey_id'];

        // 1. Draft survey MUST block alumni submissions with 403
        $draftAttempt = $this->callWithCsrf('POST', "surveys/{$surveyId}/responses", [
            'privacy_consent' => true,
            'answers'         => [
                ['question_id' => $survey['question_id'], 'choice_id' => $survey['choices']['Unemployed']],
            ],
        ], $alumniSession);
        $this->assertSame(403, $this->statusOf($draftAttempt), 'Draft (not posted) survey must reject alumni submission');

        // 2. Test addQuestion() and updateQuestion() (both invoke getQuestionById() and persist required/choices)
        $addQ = $this->callWithCsrf('POST', "surveys/{$surveyId}/questions", [
            'category_id' => $survey['category_id'],
            'text'        => 'Primary Industry Sector?',
            'type'        => 'multiple_choice',
            'options'     => ['IT & Software', 'Education', 'Government'],
            'required'    => false,
        ], $headSession);
        $this->assertContains($this->statusOf($addQ), [200, 201], $this->rawBodyOf($addQ));
        $addQBody = $this->jsonOf($addQ);
        $newQId = (int) ($addQBody['data']['id'] ?? 0);
        $this->assertGreaterThan(0, $newQId);
        $this->assertSame(['IT & Software', 'Education', 'Government'], $addQBody['data']['options'] ?? []);
        $this->assertCount(3, $addQBody['data']['choices'] ?? []);

        $updateQ = $this->callWithCsrf('POST', "surveys/questions/{$newQId}/update", [
            'category_id' => $survey['category_id'],
            'text'        => 'Updated Industry Sector?',
            'type'        => 'multiple_choice',
            'options'     => ['Technology', 'Academia'],
            'required'    => false,
        ], $headSession);
        $this->assertSame(200, $this->statusOf($updateQ), $this->rawBodyOf($updateQ));
        $updateQBody = $this->jsonOf($updateQ);
        $this->assertSame('Updated Industry Sector?', $updateQBody['data']['text'] ?? null);
        $this->assertSame(['Technology', 'Academia'], $updateQBody['data']['options'] ?? []);
        $this->assertCount(2, $updateQBody['data']['choices'] ?? []);

        // 3. Publish survey and test Batch 1 submission, duplicate block, nextBatch(), and Batch 2 submission
        $this->db->table('surveys')->where('id', $surveyId)->update(['survey_state' => 'posted']);

        $batch1Res = $this->callWithCsrf('POST', "surveys/{$surveyId}/responses", [
            'privacy_consent' => true,
            'answers'         => [
                ['question_id' => $survey['question_id'], 'choice_id' => $survey['choices']['Unemployed']],
            ],
        ], $alumniSession);
        $this->assertContains($this->statusOf($batch1Res), [200, 201], $this->rawBodyOf($batch1Res));

        // Duplicate submission in Batch 1 must be blocked with 409
        $dupBatch1 = $this->callWithCsrf('POST', "surveys/{$surveyId}/responses", [
            'privacy_consent' => true,
            'answers'         => [
                ['question_id' => $survey['question_id'], 'choice_id' => $survey['choices']['Unemployed']],
            ],
        ], $alumniSession);
        $this->assertSame(409, $this->statusOf($dupBatch1), 'Duplicate batch-1 submission must return 409');

        // Advance to Batch 2 via nextBatch()
        $nextBatchRes = $this->callWithCsrf('POST', "surveys/{$surveyId}/next-batch", [], $headSession);
        $this->assertSame(200, $this->statusOf($nextBatchRes), $this->rawBodyOf($nextBatchRes));

        $surveyRow = $this->db->table('surveys')->where('id', $surveyId)->get()->getRowArray();
        $this->assertSame(2, (int) ($surveyRow['current_batch'] ?? 0));

        // Alumni can now submit Batch 2 cleanly!
        $batch2Res = $this->callWithCsrf('POST', "surveys/{$surveyId}/responses", [
            'privacy_consent' => true,
            'answers'         => [
                ['question_id' => $survey['question_id'], 'choice_id' => $survey['choices']['Unemployed']],
            ],
        ], $alumniSession);
        $this->assertContains($this->statusOf($batch2Res), [200, 201], $this->rawBodyOf($batch2Res));

        $responses = $this->db->table('responses')
            ->where('survey_id', $surveyId)
            ->where('user_email', $alumniEmail)
            ->orderBy('survey_number', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(2, $responses);
        $this->assertSame(1, (int) $responses[0]['survey_number']);
        $this->assertSame(2, (int) $responses[1]['survey_number']);
    }

    public function testProofOfEmploymentUploadCoordinatorReviewAndResubmission(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.proof@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $coordEmail = 'coord.proof@ustp.edu.ph';
        $coordUserId = $this->seedUserAccount([
            'First_Name' => 'Cara',
            'Last_Name'  => 'Reviewer',
            'Email'      => $coordEmail,
            'Role'       => 'coordinator',
            'Campus'     => $campusId,
            'College'    => 'College of Information Technology',
        ]);
        $this->seedStaff($campusId, [
            'College_ID' => $collegeId,
            'First_Name' => 'Cara',
            'Last_Name'  => 'Reviewer',
            'Email'      => $coordEmail,
            'Role'       => 'Coordinator',
        ]);
        $coordSession = $this->authSession([
            'id'         => $coordUserId,
            'first_name' => 'Cara',
            'last_name'  => 'Reviewer',
            'name'       => 'Cara Reviewer',
            'email'      => $coordEmail,
            'role'       => 'coordinator',
            'campus'     => (string) $campusId,
            'college'    => 'College of Information Technology',
        ]);

        $alumniEmail = 'employed.grad@ustp.edu.ph';
        $alumniPk = $this->seedAlumni($collegeId, $deptId, [
            'alumni_id' => '20242001',
            'FirstName' => 'Luis',
            'LastName'  => 'Cruz',
            'Email'     => $alumniEmail,
        ]);
        $alumniUserId = $this->seedUserAccount([
            'First_Name' => 'Luis',
            'Last_Name'  => 'Cruz',
            'Email'      => $alumniEmail,
            'Role'       => 'alumni',
            'Campus'     => $campusId,
            'College'    => 'College of Information Technology',
            'account_id' => '20242001',
        ]);
        $alumniSession = $this->authSession([
            'id'         => $alumniUserId,
            'first_name' => 'Luis',
            'last_name'  => 'Cruz',
            'name'       => 'Luis Cruz',
            'email'      => $alumniEmail,
            'role'       => 'alumni',
            'campus'     => (string) $campusId,
            'account_id' => '20242001',
        ]);

        $survey = $this->seedSurveyWithEmploymentQuestion($campusId, [
            'allow_multiple_responses' => false,
            'survey_state'             => 'posted',
        ]);
        $surveyId = $survey['survey_id'];

        // 1. Submitting 'Employed' WITHOUT employment_proof must return 422
        $noProof = $this->callWithCsrf('POST', "surveys/{$surveyId}/responses", [
            'privacy_consent' => true,
            'answers'         => [
                ['question_id' => $survey['question_id'], 'choice_id' => $survey['choices']['Employed']],
            ],
        ], $alumniSession);
        $this->assertSame(422, $this->statusOf($noProof), $this->rawBodyOf($noProof));
        $noProofBody = $this->jsonOf($noProof);
        $this->assertTrue($noProofBody['requires_employment_proof'] ?? false);

        // 2. Submitting 'Employed' WITH valid PDF proof succeeds (201) & records alumni_files
        $submitRes1 = $this->submitSurveyWithUploadedProof(
            $surveyId,
            $survey['question_id'],
            $survey['choices']['Employed'],
            $alumniSession['auth_user'],
            'coe_v1.pdf'
        );
        $this->assertContains($this->statusOf($submitRes1), [200, 201], $this->rawBodyOf($submitRes1));
        $submitBody1 = $this->jsonOf($submitRes1);
        $responseId = (int) ($submitBody1['data']['response_id'] ?? $submitBody1['data']['id'] ?? 0);
        $this->assertGreaterThan(0, $responseId);

        $proofRows = $this->db->table('alumni_files')
            ->where('Alumni_ID', $alumniPk)
            ->where('File_Type', 'employment_proof')
            ->get()
            ->getResultArray();
        $this->assertCount(1, $proofRows);
        $this->assertSame('coe_v1.pdf', $proofRows[0]['Original_Name'] ?? null);

        // 3. Coordinator rejects with remarks -> response_status = 'rejected'
        $rejectRes = $this->callWithCsrf('POST', "surveys/responses/{$responseId}/review", [
            'review_status'  => 'rejected',
            'review_comment' => 'Document is blurry; please upload a clear Certificate of Employment.',
        ], $coordSession);
        $this->assertSame(200, $this->statusOf($rejectRes), $this->rawBodyOf($rejectRes));

        $rejectedRow = $this->db->table('responses')->where('id', $responseId)->get()->getRowArray();
        $this->assertSame('rejected', $rejectedRow['review_status'] ?? null);

        // 4. Alumni resubmits same batch with a clear proof PDF -> 409 lock lifted, resets to 'pending'
        $resubmitRes = $this->submitSurveyWithUploadedProof(
            $surveyId,
            $survey['question_id'],
            $survey['choices']['Employed'],
            $alumniSession['auth_user'],
            'coe_v2_clear.pdf'
        );
        $this->assertContains($this->statusOf($resubmitRes), [200, 201], $this->rawBodyOf($resubmitRes));

        $pendingAgainRow = $this->db->table('responses')->where('id', $responseId)->get()->getRowArray();
        $this->assertSame('pending', $pendingAgainRow['review_status'] ?? null);

        // 5. Coordinator approves resubmission -> response_status = 'approved'
        $approveRes = $this->callWithCsrf('POST', "surveys/responses/{$responseId}/review", [
            'review_status'  => 'approved',
            'review_comment' => 'Verified authentic COE.',
        ], $coordSession);
        $this->assertSame(200, $this->statusOf($approveRes), $this->rawBodyOf($approveRes));

        $approvedRow = $this->db->table('responses')->where('id', $responseId)->get()->getRowArray();
        $this->assertSame('approved', $approvedRow['review_status'] ?? null);

        $reviewAudit = $this->db->table('response_reviews')
            ->where('response_id', $responseId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(2, $reviewAudit);
        $this->assertSame('rejected', $reviewAudit[0]['review_status']);
        $this->assertSame('approved', $reviewAudit[1]['review_status']);
    }

    public function testFourMissedSurveysAutoInactivationReactivationAndEmployabilityExclusion(): void
    {
        $campusId = $this->seedCampus('Claveria');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $activeId = $this->seedAlumni($collegeId, $deptId, [
            'alumni_id' => '20243001',
            'Email'     => 'responsive@ustp.edu.ph',
            'Status'    => 'active',
        ]);
        $missedId = $this->seedAlumni($collegeId, $deptId, [
            'alumni_id' => '20243002',
            'Email'     => 'unresponsive@ustp.edu.ph',
            'Status'    => 'active',
        ]);

        $inactivityService = new AlumniInactivityService();

        // Simulate 4 consecutive closed, posted surveys where only `responsive@ustp.edu.ph` responds
        for ($cycle = 1; $cycle <= 4; $cycle++) {
            $s = $this->seedSurveyWithEmploymentQuestion($campusId, [
                'title'        => "Tracer Cycle {$cycle}",
                'status'       => 'closed',
                'survey_state' => 'posted',
            ]);
            $this->seedResponse($s['survey_id'], $s['question_id'], $s['choices']['Unemployed'], 'responsive@ustp.edu.ph');

            $result = $inactivityService->processClosedSurvey($s['survey_id']);
            $this->assertTrue($result['processed']);

            $missedRow = $this->db->table('alumni')->where('id', $missedId)->get()->getRowArray();
            $this->assertSame($cycle, (int) $missedRow['consecutive_missed_surveys']);

            if ($cycle < 4) {
                $this->assertSame('active', $missedRow['Status'], "Should remain active after {$cycle} missed surveys");
            } else {
                $this->assertSame('inactive', $missedRow['Status'], 'Should become inactive on 4th consecutive missed survey');
                $this->assertSame(1, $result['marked_inactive']);
            }
        }

        // Decoupling check: assigning an Alumni ID (e.g. after payment) must NOT reactivate an inactive alumnus
        $alumniModel = new AlumniModel();
        $alumniModel->assignAlumniId($missedId);
        $stillInactive = $this->db->table('alumni')->where('id', $missedId)->get()->getRowArray();
        $this->assertSame('inactive', $stillInactive['Status']);

        // Employability exclusion check via AnalyticsService
        $this->assertFalse(AnalyticsService::isActiveForCurrentAnalytics('inactive'));
        $this->assertTrue(AnalyticsService::isActiveForCurrentAnalytics('active'));
        $metrics = AnalyticsService::computeMetrics(0, 0, 1, 0, 1);
        $this->assertSame(1, $metrics['totalActiveAlumni']);
        $this->assertSame(1, $metrics['inactiveExcluded']);
        $this->assertSame(0.0, $metrics['employmentRate']);

        // Submitting a 5th open posted survey MUST auto-reactivate the inactive alumnus & reset missed count to 0
        $openSurvey = $this->seedSurveyWithEmploymentQuestion($campusId, [
            'title'        => 'Tracer Cycle 5',
            'status'       => 'open',
            'survey_state' => 'posted',
        ]);
        $missedUserId = $this->seedUserAccount([
            'Email'      => 'unresponsive@ustp.edu.ph',
            'Role'       => 'alumni',
            'Campus'     => $campusId,
            'account_id' => '20243002',
        ]);
        $missedSession = $this->authSession([
            'id'         => $missedUserId,
            'email'      => 'unresponsive@ustp.edu.ph',
            'role'       => 'alumni',
            'campus'     => (string) $campusId,
            'account_id' => '20243002',
        ]);

        $reactivateRes = $this->callWithCsrf('POST', "surveys/{$openSurvey['survey_id']}/responses", [
            'privacy_consent' => true,
            'answers'         => [
                ['question_id' => $openSurvey['question_id'], 'choice_id' => $openSurvey['choices']['Unemployed']],
            ],
        ], $missedSession);
        $this->assertContains($this->statusOf($reactivateRes), [200, 201], $this->rawBodyOf($reactivateRes));

        $reactivatedRow = $this->db->table('alumni')->where('id', $missedId)->get()->getRowArray();
        $this->assertSame('active', $reactivatedRow['Status']);
        $this->assertSame(0, (int) $reactivatedRow['consecutive_missed_surveys']);
        $this->assertSame('active', ($this->db->table('alumni')->where('id', $activeId)->get()->getRowArray())['Status']);
    }

    public function testAnalyticsParityAcrossDashboardsLiveReportsAndPdfXlsxDocxExports(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.analytics@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Information Technology', 'CITC');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $headId = $this->seedUserAccount([
            'First_Name' => 'Head',
            'Last_Name'  => 'Analytics',
            'Email'      => 'head.analytics@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);
        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.analytics@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        $coordEmail = 'coord.analytics@ustp.edu.ph';
        $coordId = $this->seedUserAccount([
            'First_Name' => 'Coord',
            'Last_Name'  => 'Analytics',
            'Email'      => $coordEmail,
            'Role'       => 'coordinator',
            'Campus'     => $campusId,
            'College'    => 'College of Information Technology',
        ]);
        $this->seedStaff($campusId, [
            'College_ID' => $collegeId,
            'Email'      => $coordEmail,
            'Role'       => 'Coordinator',
        ]);
        $coordSession = $this->authSession([
            'id'      => $coordId,
            'email'   => $coordEmail,
            'role'    => 'coordinator',
            'campus'  => (string) $campusId,
            'college' => 'College of Information Technology',
        ]);

        // Seed 4 active alumni + 1 inactive alumnus with a historical Employed answer
        // Active traced = 3 (1 Employed + 1 Self-Employed + 1 Unemployed), 1 Not Tracked
        // Inactive = 1 (historical Employed — MUST be excluded from current employability!)
        // Authoritative canonical rate = (2 / 3) * 100 = 66.7%
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20244001', 'FirstName' => 'Alice', 'Email' => 'a1@ustp.edu.ph', 'Status' => 'active']);
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20244002', 'FirstName' => 'Bob',   'Email' => 'a2@ustp.edu.ph', 'Status' => 'active']);
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20244003', 'FirstName' => 'Carol', 'Email' => 'a3@ustp.edu.ph', 'Status' => 'active']);
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20244004', 'FirstName' => 'Dave',  'Email' => 'a4@ustp.edu.ph', 'Status' => 'active']);
        $this->seedAlumni($collegeId, $deptId, ['alumni_id' => '20244005', 'FirstName' => 'Eve',   'Email' => 'a5@ustp.edu.ph', 'Status' => 'inactive']);

        $survey = $this->seedSurveyWithEmploymentQuestion($campusId, [
            'title'        => '2026 Parity Tracer Survey',
            'survey_state' => 'posted',
            'created_at'   => date('Y-m-d H:i:s', strtotime('-14 days')),
        ]);
        $this->seedResponse($survey['survey_id'], $survey['question_id'], $survey['choices']['Employed'],      'a1@ustp.edu.ph');
        $this->seedResponse($survey['survey_id'], $survey['question_id'], $survey['choices']['Self-Employed'], 'a2@ustp.edu.ph');
        $this->seedResponse($survey['survey_id'], $survey['question_id'], $survey['choices']['Unemployed'],    'a3@ustp.edu.ph');
        $this->seedResponse($survey['survey_id'], $survey['question_id'], $survey['choices']['Employed'],      'a5@ustp.edu.ph');

        $expectedRate = 66.7;

        // 1. Staff Dashboard API
        $staffDash = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($headSession)
            ->get('staff/getDashboardData');
        $this->assertSame(200, $this->statusOf($staffDash), $this->rawBodyOf($staffDash));
        $staffData = $this->jsonOf($staffDash);
        $staffRate = (float) ($staffData['employmentRate']['employmentRate'] ?? -1);
        $this->assertSame($expectedRate, $staffRate, 'Staff Dashboard employmentRate must match AnalyticsService (66.7%)');

        // 2. Coordinator Dashboard API
        $coordDash = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($coordSession)
            ->get('coordinator/dashboard-data');
        $this->assertSame(200, $this->statusOf($coordDash), $this->rawBodyOf($coordDash));
        $coordData = $this->jsonOf($coordDash);
        $coordRate = (float) ($coordData['employmentRate'] ?? -1);
        $this->assertSame($expectedRate, $coordRate, 'Coordinator Dashboard employmentRate must match AnalyticsService (66.7%)');

        // 3. Live Reports API (Head Admin)
        $liveReport = $this->callWithCsrf('POST', 'reports/live-data', [
            'survey_id' => $survey['survey_id'],
        ], $headSession);
        $this->assertSame(200, $this->statusOf($liveReport), $this->rawBodyOf($liveReport));
        $liveData = $this->jsonOf($liveReport);
        $liveRate = (float) ($liveData['summary']['employment_rate'] ?? -1);
        $this->assertSame($expectedRate, $liveRate, 'Live Reports employment_rate must match AnalyticsService (66.7%)');

        // All three live JSON surfaces report identical rate
        $this->assertSame($staffRate, $coordRate);
        $this->assertSame($staffRate, $liveRate);

        // 4. XLSX Export via reports/generate — parse real workbook and verify 66.7%
        $xlsxRes = $this->callWithCsrf('POST', 'reports/generate', [
            'survey_id'   => $survey['survey_id'],
            'report_type' => 'alumni_tracer',
            'format'      => 'xlsx',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($xlsxRes), $this->rawBodyOf($xlsxRes));
        $xlsxBytes = $this->rawBodyOf($xlsxRes);
        $this->assertStringStartsWith('PK', $xlsxBytes, 'XLSX export must return a valid OOXML ZIP binary');
        $tmpXlsx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'parity_test_' . bin2hex(random_bytes(4)) . '.xlsx';
        file_put_contents($tmpXlsx, $xlsxBytes);
        $this->tempFilesToCleanup[] = $tmpXlsx;
        $spreadsheet = IOFactory::load($tmpXlsx);
        $xlsxText = '';
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            foreach ($sheet->toArray() as $row) {
                $xlsxText .= ' ' . implode(' ', array_map(static fn ($v): string => (string) $v, $row));
            }
        }
        $this->assertStringContainsString('66.7%', $xlsxText, 'XLSX alumni_tracer export must contain canonical 66.7% employability rate');

        // 5. DOCX Export via reports/generate — inspect word/document.xml and verify 66.7%
        $docxRes = $this->callWithCsrf('POST', 'reports/generate', [
            'survey_id'   => $survey['survey_id'],
            'report_type' => 'alumni_tracer',
            'format'      => 'docx',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($docxRes), $this->rawBodyOf($docxRes));
        $docxBytes = $this->rawBodyOf($docxRes);
        $this->assertStringStartsWith('PK', $docxBytes, 'DOCX export must return a valid OOXML ZIP binary');
        $tmpDocx = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'parity_test_' . bin2hex(random_bytes(4)) . '.docx';
        file_put_contents($tmpDocx, $docxBytes);
        $this->tempFilesToCleanup[] = $tmpDocx;
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmpDocx) === true);
        $docXml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('66.7%', strip_tags($docXml), 'DOCX alumni_tracer export must contain canonical 66.7% employability rate');

        // 6. PDF Export via reports/generate — verify valid PDF header and non-empty rendered bytes
        $pdfRes = $this->callWithCsrf('POST', 'reports/generate', [
            'survey_id'   => $survey['survey_id'],
            'report_type' => 'alumni_tracer',
            'format'      => 'pdf',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($pdfRes), $this->rawBodyOf($pdfRes));
        $pdfBytes = $this->rawBodyOf($pdfRes);
        $this->assertStringStartsWith('%PDF-', $pdfBytes, 'PDF export must return a valid PDF binary');
        $this->assertGreaterThan(1000, strlen($pdfBytes));

        // 7. Verify CoordinatorController counts 'approved' review_status as reviewed (not pending)
        $this->db->table('responses')
            ->where('survey_id', $survey['survey_id'])
            ->update(['review_status' => 'approved']);
        $coordDashAfterApprove = $this->withSession($coordSession)->get('coordinator/dashboard-data');
        $this->assertSame(200, $this->statusOf($coordDashAfterApprove), $this->rawBodyOf($coordDashAfterApprove));
        $coordDashJson = $this->jsonOf($coordDashAfterApprove);
        $this->assertSame(4, (int) ($coordDashJson['surveySummary']['reviewedCount'] ?? -1), 'All 4 approved responses must be counted under reviewedCount');
        $this->assertSame(0, (int) ($coordDashJson['surveySummary']['pendingCount'] ?? -1), 'Approved responses must not be miscounted as pending');

        // 8. Verify SurveyController wizard create preserves analytics_key
        $createRes = $this->callWithCsrf('POST', 'surveys/create', [
            'title'         => 'Analytics Key Persistence Check',
            'description'   => 'Ensures normalizeCategoriesInput preserves analytics_key',
            'open_datetime' => date('Y-m-d H:i:s', strtotime('-1 hour')),
            'close_datetime'=> date('Y-m-d H:i:s', strtotime('+5 days')),
            'categories'    => [
                [
                    'name'      => 'Employment',
                    'questions' => [
                        [
                            'text'         => 'Current Work Status',
                            'type'         => 'multiple_choice',
                            'required'     => true,
                            'analyticsKey' => 'employment_status',
                            'options'      => ['Employed', 'Unemployed'],
                        ],
                    ],
                ],
            ],
        ], $headSession);
        $this->assertContains($this->statusOf($createRes), [200, 201], $this->rawBodyOf($createRes));
        $createdJson = $this->jsonOf($createRes);
        $createdSurveyId = (int) ($createdJson['data']['id'] ?? 0);
        $this->assertGreaterThan(0, $createdSurveyId);
        $savedQ = $this->db->table('questions q')
            ->select('q.analytics_key')
            ->join('categories c', 'c.id = q.category_id')
            ->where('c.survey_id', $createdSurveyId)
            ->where('q.question_text', 'Current Work Status')
            ->get()
            ->getRowArray();
        $this->assertSame('employment_status', (string) ($savedQ['analytics_key'] ?? ''), 'Survey wizard create must preserve analytics_key');
    }

    public function testSectorIndustryAndGenderAnalyticsParityAndIsolation(): void
    {
        $campusA = $this->seedCampus('Campus A Sector');
        $collegeA = $this->seedCollege($campusA, 'College of Computing', 'CC');
        $deptA = $this->seedDepartment($campusA, $collegeA, 'BSIT', 'BSIT');

        $campusB = $this->seedCampus('Campus B Sector');
        $collegeB = $this->seedCollege($campusB, 'College of Agriculture', 'CA');
        $deptB = $this->seedDepartment($campusB, $collegeB, 'BSA', 'BSA');

        $headAEmail = 'head.sector.a@ustp.edu.ph';
        $headAId = $this->seedUserAccount([
            'First_Name' => 'Head',
            'Last_Name'  => 'SectorA',
            'Email'      => $headAEmail,
            'Role'       => 'head_admin',
            'Campus'     => $campusA,
        ]);
        $this->seedStaff($campusA, ['Email' => $headAEmail, 'Role' => 'Head Admin']);
        $headASession = $this->authSession([
            'id'     => $headAId,
            'email'  => $headAEmail,
            'role'   => 'head_admin',
            'campus' => (string) $campusA,
        ]);

        $coordAEmail = 'coord.sector.a@ustp.edu.ph';
        $coordAId = $this->seedUserAccount([
            'First_Name' => 'Coord',
            'Last_Name'  => 'SectorA',
            'Email'      => $coordAEmail,
            'Role'       => 'coordinator',
            'Campus'     => $campusA,
            'College'    => 'College of Computing',
        ]);
        $this->seedStaff($campusA, [
            'College_ID' => $collegeA,
            'Email'      => $coordAEmail,
            'Role'       => 'Coordinator',
        ]);
        $coordASession = $this->authSession([
            'id'      => $coordAId,
            'email'   => $coordAEmail,
            'role'    => 'coordinator',
            'campus'  => (string) $campusA,
            'college' => 'College of Computing',
        ]);

        // 1. Create survey with pre-made Employment Status, Employment Sector, and Industry Sector questions
        $createRes = $this->callWithCsrf('POST', 'surveys/create', [
            'title'          => '2026 Sector & Gender Tracer Survey',
            'description'    => 'Verifies employment_sector, industry_sector, and gender analytics',
            'open_datetime'  => date('Y-m-d H:i:s', strtotime('+1 hour')),
            'close_datetime' => date('Y-m-d H:i:s', strtotime('+30 days')),
            'categories'     => [
                [
                    'name'      => 'Employment Status',
                    'questions' => [
                        [
                            'text'         => 'What is your employment status?',
                            'type'         => 'multiple_choice',
                            'required'     => true,
                            'analyticsKey' => 'employment_status',
                            'options'      => ['Employed', 'Self-Employed', 'Unemployed'],
                        ],
                    ],
                ],
                [
                    'name'      => 'Employment Information',
                    'questions' => [
                        [
                            'text'         => 'What sector or type of organization are you employed in?',
                            'type'         => 'multiple_choice',
                            'required'     => true,
                            'analyticsKey' => 'employment_sector',
                            'options'      => ['Public / Government', 'Private Sector', 'Self-Employed / Own Business', 'NGO / Non-Profit'],
                        ],
                        [
                            // Intentionally omit analyticsKey to verify automatic server-side inference!
                            'text'     => 'Which industry sector does your current work belong to?',
                            'type'     => 'multiple_choice',
                            'required' => true,
                            'options'  => [
                                'Information Technology & BPO',
                                'Education & Academe',
                                'Agriculture, Forestry & Fisheries',
                                'Healthcare & Medical Services',
                                'Other Industry',
                            ],
                        ],
                    ],
                ],
            ],
        ], $headASession);

        $this->assertContains($this->statusOf($createRes), [200, 201], $this->rawBodyOf($createRes));
        $surveyId = (int) ($this->jsonOf($createRes)['data']['id'] ?? 0);
        $this->assertGreaterThan(0, $surveyId);

        // Publish survey so Coordinator PDF export picks it up as latest posted survey
        $this->db->table('surveys')->where('id', $surveyId)->update([
            'survey_state'  => 'posted',
            'status'        => 'open',
            'open_datetime' => date('Y-m-d H:i:s', strtotime('-14 days')),
        ]);

        // Load persisted questions and verify analytics_key + delete lock (403)
        $qRows = $this->db->table('questions q')
            ->select('q.id, q.question_text, q.analytics_key')
            ->join('categories c', 'c.id = q.category_id')
            ->where('c.survey_id', $surveyId)
            ->get()
            ->getResultArray();

        $qByKey = [];
        foreach ($qRows as $qr) {
            $qByKey[(string) ($qr['analytics_key'] ?? '')] = (int) $qr['id'];
        }
        $this->assertArrayHasKey('employment_status', $qByKey);
        $this->assertArrayHasKey('employment_sector', $qByKey, 'employment_sector analytics_key must persist');
        $this->assertArrayHasKey('industry_sector', $qByKey, 'industry_sector analytics_key must be inferred and persisted');

        $delSector = $this->callWithCsrf('DELETE', 'surveys/questions/' . $qByKey['employment_sector'], [], $headASession);
        $this->assertSame(403, $this->statusOf($delSector), 'Deleting pre-made employment_sector question must be blocked (403)');
        $delIndustry = $this->callWithCsrf('DELETE', 'surveys/questions/' . $qByKey['industry_sector'], [], $headASession);
        $this->assertSame(403, $this->statusOf($delIndustry), 'Deleting pre-made industry_sector question must be blocked (403)');

        // Build choice lookup [question_id][choice_text] => choice_id
        $choiceMap = [];
        $allChoices = $this->db->table('choices')
            ->whereIn('question_id', array_values($qByKey))
            ->get()
            ->getResultArray();
        foreach ($allChoices as $ch) {
            $choiceMap[(int) $ch['question_id']][(string) $ch['choice_text']] = (int) $ch['id'];
        }

        // 2. Seed alumni in Campus A (4 active + 1 inactive) and Campus B (1 active)
        $this->seedAlumni($collegeA, $deptA, ['alumni_id' => '20245001', 'FirstName' => 'Mark',  'Email' => 'a_male@ustp.edu.ph',         'Status' => 'active',   'sex' => 'Male',   'GraduationYear' => '2024']);
        $this->seedAlumni($collegeA, $deptA, ['alumni_id' => '20245002', 'FirstName' => 'Maria', 'Email' => 'a_female_emp@ustp.edu.ph',   'Status' => 'active',   'sex' => 'Female', 'GraduationYear' => '2024']);
        $this->seedAlumni($collegeA, $deptA, ['alumni_id' => '20245003', 'FirstName' => 'Liza',  'Email' => 'a_female_unemp@ustp.edu.ph', 'Status' => 'active',   'sex' => 'Female', 'GraduationYear' => '2024']);
        $this->seedAlumni($collegeA, $deptA, ['alumni_id' => '20245004', 'FirstName' => 'Alex',  'Email' => 'a_unspec@ustp.edu.ph',       'Status' => 'active',   'sex' => null,     'GraduationYear' => '2024']);
        $this->seedAlumni($collegeA, $deptA, ['alumni_id' => '20245005', 'FirstName' => 'Carl',  'Email' => 'a_inactive@ustp.edu.ph',     'Status' => 'inactive', 'sex' => 'Male',   'GraduationYear' => '2024']);
        $this->seedAlumni($collegeB, $deptB, ['alumni_id' => '20245006', 'FirstName' => 'Ben',   'Email' => 'b_male@ustp.edu.ph',         'Status' => 'active',   'sex' => 'Male',   'GraduationYear' => '2024']);

        $seedMultiAnswerResponse = function (string $email, string $empChoice, ?string $sectorChoice, ?string $industryChoice) use ($surveyId, $qByKey, $choiceMap): void {
            $this->db->table('responses')->insert([
                'survey_id'     => $surveyId,
                'user_id'       => null,
                'user_name'     => $email,
                'user_email'    => $email,
                'submitted_at'  => date('Y-m-d H:i:s'),
                'review_status' => 'approved',
            ]);
            $respId = (int) $this->db->insertID();
            $this->db->table('answers')->insert([
                'response_id' => $respId,
                'question_id' => $qByKey['employment_status'],
                'choice_id'   => $choiceMap[$qByKey['employment_status']][$empChoice],
                'answer_text' => $empChoice,
            ]);
            if ($sectorChoice !== null) {
                $this->db->table('answers')->insert([
                    'response_id' => $respId,
                    'question_id' => $qByKey['employment_sector'],
                    'choice_id'   => $choiceMap[$qByKey['employment_sector']][$sectorChoice],
                    'answer_text' => $sectorChoice,
                ]);
            }
            if ($industryChoice !== null) {
                $this->db->table('answers')->insert([
                    'response_id' => $respId,
                    'question_id' => $qByKey['industry_sector'],
                    'choice_id'   => $choiceMap[$qByKey['industry_sector']][$industryChoice],
                    'answer_text' => $industryChoice,
                ]);
            }
        };

        $seedMultiAnswerResponse('a_male@ustp.edu.ph',         'Employed',   'Private Sector',      'Information Technology & BPO');
        $seedMultiAnswerResponse('a_female_emp@ustp.edu.ph',   'Employed',   'Public / Government', 'Education & Academe');
        $seedMultiAnswerResponse('a_female_unemp@ustp.edu.ph', 'Unemployed', null,                  null);
        $seedMultiAnswerResponse('a_inactive@ustp.edu.ph',     'Employed',   'Private Sector',      'Healthcare & Medical Services');
        $seedMultiAnswerResponse('b_male@ustp.edu.ph',         'Employed',   'NGO / Non-Profit',    'Agriculture, Forestry & Fisheries');

        // 3. Query Head Admin Dashboard, Coordinator Dashboard, and Live Report Hub
        $staffRes = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($headASession)
            ->get('staff/getDashboardData');
        $this->assertSame(200, $this->statusOf($staffRes), $this->rawBodyOf($staffRes));
        $staffJson = $this->jsonOf($staffRes);

        $coordRes = $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->withSession($coordASession)
            ->get('coordinator/dashboard-data');
        $this->assertSame(200, $this->statusOf($coordRes), $this->rawBodyOf($coordRes));
        $coordJson = $this->jsonOf($coordRes);

        $liveRes = $this->callWithCsrf('POST', 'reports/live-data', [
            'survey_id' => $surveyId,
        ], $headASession);
        $this->assertSame(200, $this->statusOf($liveRes), $this->rawBodyOf($liveRes));
        $liveJson = $this->jsonOf($liveRes);

        // Verify exact mathematical parity and inactive/cross-campus exclusion across ALL 3 surfaces
        foreach (['StaffDashboard' => $staffJson, 'CoordinatorDashboard' => $coordJson, 'LiveReports' => $liveJson] as $surface => $payload) {
            $g = $payload['genderAnalytics'] ?? [];
            $this->assertSame(4, (int) ($g['totalActive'] ?? -1), "{$surface}: totalActive must exclude inactive and Campus B alumni");
            $this->assertSame(1, (int) ($g['maleCount'] ?? -1), "{$surface}: maleCount must be 1");
            $this->assertSame(2, (int) ($g['femaleCount'] ?? -1), "{$surface}: femaleCount must be 2");
            $this->assertSame(1, (int) ($g['unspecifiedCount'] ?? -1), "{$surface}: unspecifiedCount must be 1");

            $groupsByLabel = [];
            foreach (($g['groups'] ?? []) as $grp) {
                $groupsByLabel[(string) ($grp['label'] ?? '')] = $grp;
            }
            $this->assertSame(100.0, (float) ($groupsByLabel['Male']['employmentRate'] ?? -1), "{$surface}: Male employmentRate must be 100.0%");
            $this->assertSame(50.0, (float) ($groupsByLabel['Female']['employmentRate'] ?? -1), "{$surface}: Female employmentRate must be 50.0%");
            $this->assertSame(1, (int) ($groupsByLabel['Unspecified']['notTracked'] ?? -1), "{$surface}: Unspecified notTracked must be 1");

            $s = $payload['sectorAnalytics'] ?? [];
            $this->assertSame(2, (int) ($s['totalAnswered'] ?? -1), "{$surface}: sector totalAnswered must be 2 (excluding inactive and Campus B)");
            $this->assertSame(1, (int) ($s['publicCount'] ?? -1), "{$surface}: publicCount must be 1");
            $this->assertSame(1, (int) ($s['privateCount'] ?? -1), "{$surface}: privateCount must be 1");
            $this->assertSame(0, (int) ($s['ngoCount'] ?? -1), "{$surface}: Campus B NGO must not leak into Campus A/College A");
            $this->assertSame(50.0, (float) ($s['publicPct'] ?? -1), "{$surface}: publicPct must be 50.0%");
            $this->assertSame(50.0, (float) ($s['privatePct'] ?? -1), "{$surface}: privatePct must be 50.0%");

            $ind = $payload['industryAnalytics'] ?? [];
            $this->assertSame(2, (int) ($ind['totalAnswered'] ?? -1), "{$surface}: industry totalAnswered must be 2");
            $indLabels = array_column($ind['items'] ?? [], 'label');
            $this->assertContains('Information Technology & BPO', $indLabels, "{$surface}: IT & BPO must be present");
            $this->assertContains('Education & Academe', $indLabels, "{$surface}: Education & Academe must be present");
            $this->assertNotContains('Healthcare & Medical Services', $indLabels, "{$surface}: inactive alumnus industry must be excluded");
            $this->assertNotContains('Agriculture, Forestry & Fisheries', $indLabels, "{$surface}: Campus B industry must be excluded");
        }

        // Exact structural equality between Head Admin and Coordinator when scoped to the same college/campus
        $this->assertSame($staffJson['genderAnalytics'], $coordJson['genderAnalytics']);
        $this->assertSame($staffJson['sectorAnalytics'], $coordJson['sectorAnalytics']);
        $this->assertSame($staffJson['industryAnalytics'], $coordJson['industryAnalytics']);

        // 4. Verify Coordinator Executive Summary PDF renders cleanly with the new analytics tables
        $pdfRes = $this->callWithCsrf('POST', 'coordinator/dashboard-summary/export', [
            'batch' => 'all',
        ], $coordASession);
        $this->assertSame(200, $this->statusOf($pdfRes), $this->rawBodyOf($pdfRes));
        $pdfBytes = $this->rawBodyOf($pdfRes);
        $this->assertStringStartsWith('%PDF-', $pdfBytes, 'Coordinator Executive Summary PDF must return a valid PDF binary');
        $this->assertGreaterThan(1000, strlen($pdfBytes));
    }

    /**
     * Invoke SurveyController::submitResponse() with a real PDF TestUploadedFile for Proof of Employment.
     *
     * @param array<string, mixed> $authUser
     */
    private function submitSurveyWithUploadedProof(
        int $surveyId,
        int $questionId,
        int $choiceId,
        array $authUser,
        string $originalFilename
    ): \CodeIgniter\HTTP\ResponseInterface {
        $tmpPdf = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'proof_' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($tmpPdf, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<<>>\n%%EOF\n");
        $this->tempFilesToCleanup[] = $tmpPdf;

        $uploaded = new TestUploadedFile($tmpPdf, $originalFilename, 'application/pdf', filesize($tmpPdf) ?: 64, UPLOAD_ERR_OK);

        session()->set('auth_user', $authUser);

        $appConfig = new AppConfig();
        $uri = new SiteURI($appConfig, "surveys/{$surveyId}/responses");
        $request = new IncomingRequest($appConfig, $uri, null, new UserAgent());
        $request->setMethod('POST');
        $request->setGlobal('post', [
            'privacy_consent' => '1',
            'answers'         => json_encode([
                ['question_id' => $questionId, 'choice_id' => $choiceId],
            ]),
        ]);

        // Attach our TestUploadedFile directly to the request's FileCollection
        $collection = new FileCollection();
        $ref = new \ReflectionProperty(FileCollection::class, 'files');
        $ref->setValue($collection, ['employment_proof' => $uploaded]);

        $reqFilesProp = new \ReflectionProperty(IncomingRequest::class, 'files');
        $reqFilesProp->setValue($request, $collection);

        $response = Services::response(null, false);
        $controller = new SurveyController();
        $controller->initController($request, $response, Services::logger());

        return $controller->submitResponse($surveyId);
    }
}
