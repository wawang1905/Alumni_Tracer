<?php

namespace Tests\Support;

use CodeIgniter\Database\BaseConnection;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use CodeIgniter\Test\TestResponse;
use Config\Services;
use Tests\Support\Database\TestSchemaManager;

/**
 * Base test case backed by an isolated PostgreSQL test schema (`ci4_test`)
 * with real CSRF cookie/header helpers and reusable domain fixture seeders.
 */
abstract class PostgresFeatureTestCase extends CIUnitTestCase
{
    use FeatureTestTrait;

    /** @var BaseConnection */
    protected $db;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = TestSchemaManager::ensureSchema();
        TestSchemaManager::resetTables($this->db);

        // Clear any lingering CSRF cookies, auth sessions, or caches
        $_COOKIE = [];
        $_FILES  = [];
        Services::resetSingle('security');
        Services::resetSingle('filters');
        cache()->clean();
    }

    protected function tearDown(): void
    {
        $_COOKIE = [];
        $_FILES  = [];
        parent::tearDown();
    }

    /**
     * Build a valid session payload for an authenticated role.
     *
     * @param array<string, mixed> $overrides
     * @return array{auth_user: array<string, mixed>}
     */
    protected function authSession(array $overrides): array
    {
        return [
            'auth_user' => array_merge([
                'id'               => 1,
                'first_name'       => 'Test',
                'last_name'        => 'User',
                'name'             => 'Test User',
                'email'            => 'test@ustp.edu.ph',
                'role'             => 'alumni',
                'campus'           => '',
                'college'          => '',
                'department'       => '',
                'account_id'       => null,
                'auth_provider'    => 'local',
                'authenticated_at' => time(),
            ], $overrides),
        ];
    }

    /**
     * Prepare a valid CSRF cookie + X-CSRF-TOKEN header pair without disabling CSRF.
     *
     * @param array<string, string> $extraHeaders
     * @return array<string, string>
     */
    protected function prepareCsrfHeaders(array $extraHeaders = []): array
    {
        $token = bin2hex(random_bytes(16));
        $_COOKIE['csrf_cookie_name'] = $token;
        service('superglobals')->setCookie('csrf_cookie_name', $token);
        Services::resetSingle('security');

        return array_merge([
            'X-CSRF-TOKEN'     => $token,
            'X-Requested-With' => 'XMLHttpRequest',
        ], $extraHeaders);
    }

    /**
     * Perform an HTTP request with valid CSRF cookie + header and optional JSON body & session.
     *
     * @param array<string, mixed>|null $jsonBody
     * @param array<string, mixed>      $session
     * @param array<string, string>     $extraHeaders
     */
    protected function callWithCsrf(
        string $method,
        string $path,
        ?array $jsonBody = null,
        array $session = [],
        array $extraHeaders = []
    ): TestResponse {
        $headers = $this->prepareCsrfHeaders($extraHeaders);
        $builder = $this->withHeaders($headers);

        if ($session !== []) {
            $builder = $builder->withSession($session);
        }

        if ($jsonBody !== null) {
            $builder = $builder->withBodyFormat('json');
            return $builder->call(strtoupper($method), $path, $jsonBody);
        }

        return $builder->call(strtoupper($method), $path);
    }

    /**
     * Perform a form-encoded POST/PUT/DELETE request with valid CSRF cookie + header.
     *
     * @param array<string, mixed>  $params
     * @param array<string, mixed>  $session
     * @param array<string, string> $extraHeaders
     */
    protected function callFormWithCsrf(
        string $method,
        string $path,
        array $params = [],
        array $session = [],
        array $extraHeaders = []
    ): TestResponse {
        $headers = $this->prepareCsrfHeaders($extraHeaders);
        $builder = $this->withHeaders($headers);

        if ($session !== []) {
            $builder = $builder->withSession($session);
        }

        return $builder->call(strtoupper($method), $path, $params);
    }

    protected function statusOf(TestResponse|\CodeIgniter\HTTP\ResponseInterface $res): int
    {
        return $res instanceof TestResponse
            ? $res->response()->getStatusCode()
            : $res->getStatusCode();
    }

    protected function rawBodyOf(TestResponse|\CodeIgniter\HTTP\ResponseInterface $res): string
    {
        return (string) ($res instanceof TestResponse
            ? $res->response()->getBody()
            : $res->getBody());
    }

    /**
     * @return array<string, mixed>
     */
    protected function jsonOf(TestResponse|\CodeIgniter\HTTP\ResponseInterface $res): array
    {
        $decoded = json_decode($this->rawBodyOf($res), true);

        return is_array($decoded) ? $decoded : [];
    }

    // ── Fixture Seeders ─────────────────────────────────────────────────────

    protected function seedCampus(string $name = 'Claveria', string $abbr = 'USTP-C', ?string $headEmail = null): int
    {
        $this->db->table('campuses')->insert([
            'School_Name'        => 'USTP',
            'Abbreviation'       => $abbr,
            'Campus'             => $name,
            'Address'            => $name . ', Misamis Oriental',
            'Alumni_Head_Email'  => $headEmail,
            'alumni_assoc_name'  => 'USTPAA-' . strtoupper($name),
            'id_signatory_name'  => 'Campus Director',
            'id_signatory_title' => 'Alumni Affairs Head',
        ]);

        return (int) $this->db->insertID();
    }

    protected function seedCollege(int $campusId, string $name = 'College of Information Technology', string $abbr = 'CITC'): int
    {
        $this->db->table('colleges')->insert([
            'Campus_ID'    => $campusId,
            'College_Name' => $name,
            'Abbreviation' => $abbr,
        ]);

        return (int) $this->db->insertID();
    }

    protected function seedDepartment(int $campusId, int $collegeId, string $name = 'BS Information Technology', string $abbr = 'BSIT'): int
    {
        $this->db->table('departments')->insert([
            'Campus_ID'       => $campusId,
            'College_ID'      => $collegeId,
            'Department_Name' => $name,
            'Abbreviation'    => $abbr,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function seedUserAccount(array $overrides = []): int
    {
        $data = array_merge([
            'First_Name' => 'Test',
            'Last_Name'  => 'Account',
            'Role'       => 'head_admin',
            'Email'      => 'user_' . bin2hex(random_bytes(4)) . '@ustp.edu.ph',
            'College'    => '',
            'Department' => '',
            'Campus'     => null,
            'account_id' => null,
            'Password'   => password_hash('ValidPass123!', PASSWORD_BCRYPT),
            'status'     => 'Active',
        ], $overrides);

        $this->db->table('user_accounts')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function seedStaff(int $campusId, array $overrides = []): int
    {
        $data = array_merge([
            'Campus_ID'     => $campusId,
            'College_ID'    => null,
            'Department_ID' => null,
            'First_Name'    => 'Staff',
            'Last_Name'     => 'Member',
            'Email'         => 'staff_' . bin2hex(random_bytes(4)) . '@ustp.edu.ph',
            'Position'      => 'Program Coordinator',
            'Role'          => 'Coordinator',
            'Status'        => 'Active',
        ], $overrides);

        $this->db->table('staffs')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function seedAlumni(int $collegeId, int $departmentId, array $overrides = []): int
    {
        $data = array_merge([
            'alumni_id'                  => null,
            'FirstName'                  => 'Juan',
            'LastName'                   => 'Dela Cruz',
            'Email'                      => 'alumni_' . bin2hex(random_bytes(4)) . '@ustp.edu.ph',
            'GraduationYear'             => 2024,
            'College_ID'                 => $collegeId,
            'Department_ID'              => $departmentId,
            'Status'                     => 'active',
            'consecutive_missed_surveys' => 0,
        ], $overrides);

        $this->db->table('alumni')->insert($data);

        return (int) $this->db->insertID();
    }

    protected function seedPaymentPurpose(string $code = 'alumni_id', string $name = 'Alumni ID Fee', float $defaultAmount = 150.0): int
    {
        $this->db->table('payment_purposes')->insert([
            'code'           => $code,
            'name'           => $name,
            'description'    => $name,
            'default_amount' => $defaultAmount,
            'is_active'      => true,
        ]);

        return (int) $this->db->insertID();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function seedPayment(int $purposeId, array $overrides = []): int
    {
        $data = array_merge([
            'transaction_ref'    => 'TXN-' . strtoupper(bin2hex(random_bytes(5))),
            'alumni_id'          => null,
            'payer_name'         => 'Juan Dela Cruz',
            'payer_email'        => 'juan@ustp.edu.ph',
            'campus_id'          => 1,
            'college_id'         => 1,
            'payment_type'       => 'alumni_id',
            'payment_purpose_id' => $purposeId,
            'description'        => 'Alumni ID Fee',
            'amount'             => 150.00,
            'payment_method'     => 'cash',
            'status'             => 'pending',
            'submitted_by_role'  => 'coordinator',
        ], $overrides);

        $this->db->table('payments')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function seedEvent(int $campusId, array $overrides = []): int
    {
        $data = array_merge([
            'Name'      => 'Homecoming ' . bin2hex(random_bytes(2)),
            'Date'      => date('Y-m-d', strtotime('+10 days')),
            'time'      => '09:00:00',
            'time_end'  => '12:00:00',
            'Location'  => 'Main Auditorium',
            'Status'    => 'upcoming',
            'campus_id' => $campusId,
        ], $overrides);

        $this->db->table('events')->insert($data);

        return (int) $this->db->insertID();
    }

    /**
     * Seed a complete survey with a category and an employment-status multiple-choice question.
     *
     * @param array<string, mixed> $surveyOverrides
     * @return array{survey_id: int, category_id: int, question_id: int, choices: array<string, int>}
     */
    protected function seedSurveyWithEmploymentQuestion(int $campusId, array $surveyOverrides = []): array
    {
        $this->db->table('surveys')->insert(array_merge([
            'title'                    => 'Graduate Tracer Survey',
            'description'              => 'Employment tracking survey',
            'status'                   => 'open',
            'survey_state'             => 'posted',
            'allow_multiple_responses' => true,
            'current_batch'            => 1,
            'campus_id'                => $campusId,
            'Campus_ID'                => $campusId,
            'created_at'               => date('Y-m-d H:i:s', strtotime('-14 days')),
        ], $surveyOverrides));
        $surveyId = (int) $this->db->insertID();

        $this->db->table('categories')->insert([
            'survey_id'     => $surveyId,
            'category_name' => 'Employment Profile',
            'order_number'  => 1,
        ]);
        $categoryId = (int) $this->db->insertID();

        $this->db->table('questions')->insert([
            'question_text'  => 'What is your current employment status?',
            'question_type'  => 'multiple_choice',
            'analytics_key'  => 'employment_status',
            'category_id'    => $categoryId,
            'required'       => true,
            'question_order' => 1,
        ]);
        $questionId = (int) $this->db->insertID();

        $choiceIds = [];
        foreach (['Employed', 'Self-Employed', 'Unemployed'] as $label) {
            $this->db->table('choices')->insert([
                'question_id' => $questionId,
                'choice_text' => $label,
            ]);
            $choiceIds[$label] = (int) $this->db->insertID();
        }

        return [
            'survey_id'   => $surveyId,
            'category_id' => $categoryId,
            'question_id' => $questionId,
            'choices'     => $choiceIds,
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function seedResponse(int $surveyId, int $questionId, ?int $choiceId, string $email, array $overrides = []): int
    {
        $this->db->table('responses')->insert(array_merge([
            'survey_id'     => $surveyId,
            'user_email'    => $email,
            'user_name'     => 'Alumni Respondent',
            'survey_number' => 1,
            'review_status' => 'pending',
            'submitted_at'  => date('Y-m-d H:i:s'),
        ], $overrides));
        $responseId = (int) $this->db->insertID();

        $this->db->table('answers')->insert([
            'response_id' => $responseId,
            'question_id' => $questionId,
            'choice_id'   => $choiceId,
            'answer_text' => null,
        ]);

        return $responseId;
    }
}
