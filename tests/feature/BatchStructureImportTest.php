<?php

namespace Tests\Feature;

use App\Controllers\AlumniController;
use App\Models\AlumniModel;
use App\Services\BatchStructureImportService;
use CodeIgniter\HTTP\Files\FileCollection;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\SiteURI;
use CodeIgniter\HTTP\UserAgent;
use Config\App as AppConfig;
use Config\Services;
use Tests\Support\HTTP\TestUploadedFile;
use Tests\Support\PostgresFeatureTestCase;

/**
 * Verifies Head Admin Excel/CSV imports persist Colleges, Departments, AND Alumni records
 * end-to-end (including AlumniModel strict validation with integer GraduationYear).
 *
 * @internal
 */
final class BatchStructureImportTest extends PostgresFeatureTestCase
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

        parent::tearDown();
    }

    public function testAlumniModelAcceptsIntegerAndStringFourDigitGraduationYears(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.val@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Engineering', 'COE');
        $deptId = $this->seedDepartment($campusId, $collegeId, 'BS Information Technology', 'BSIT');

        $alumniModel = new AlumniModel();

        $intYearId = $alumniModel->insert([
            'alumni_id'      => null,
            'FirstName'      => 'Juan',
            'LastName'       => 'Dela Cruz',
            'Email'          => null,
            'GraduationYear' => 2025,
            'Status'         => 'pending',
            'College_ID'     => $collegeId,
            'Department_ID'  => $deptId,
        ]);
        $this->assertNotFalse($intYearId, 'Integer GraduationYear must pass AlumniModel validation: ' . json_encode($alumniModel->errors()));

        $strYearId = $alumniModel->insert([
            'alumni_id'      => null,
            'FirstName'      => 'Maria',
            'LastName'       => 'Santos',
            'Email'          => null,
            'GraduationYear' => '2026',
            'Status'         => 'pending',
            'College_ID'     => $collegeId,
            'Department_ID'  => $deptId,
        ]);
        $this->assertNotFalse($strYearId, 'String GraduationYear must pass AlumniModel validation: ' . json_encode($alumniModel->errors()));

        foreach ([202, '202', '20255', 'abcd', -2025, 20.25] as $badYear) {
            $badResult = $alumniModel->insert([
                'FirstName'      => 'Bad',
                'LastName'       => 'Year',
                'GraduationYear' => $badYear,
                'Status'         => 'pending',
                'College_ID'     => $collegeId,
                'Department_ID'  => $deptId,
            ]);
            $this->assertFalse($badResult, 'Invalid GraduationYear ' . var_export($badYear, true) . ' must fail validation.');
        }
    }

    public function testHeadAdminBatchCollegesExcelImportPersistsCollegesDepartmentsAndAlumniIdempotently(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.import@ustp.edu.ph');
        $headId = $this->seedUserAccount([
            'First_Name' => 'Joshua',
            'Last_Name'  => 'Admin',
            'Email'      => 'head.import@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);
        $headUser = [
            'id'               => $headId,
            'first_name'       => 'Joshua',
            'last_name'        => 'Admin',
            'name'             => 'Joshua Admin',
            'email'            => 'head.import@ustp.edu.ph',
            'role'             => 'head_admin',
            'campus'           => (string) $campusId,
            'college'          => '',
            'department'       => '',
            'account_id'       => null,
            'auth_provider'    => 'local',
            'authenticated_at' => time(),
        ];

        $this->db->table('alumni_batches')->insert([
            'GraduationYear' => 2025,
            'Campus_ID'      => $campusId,
        ]);

        $rows = [
            ['College Name', 'College Abbreviation', 'Department Name', 'Department Abbreviation', 'First Name', 'Last Name', 'Sex', 'Suffix'],
            ['College of Engineering', 'coe', 'BS Information Technology', 'bsit', 'juan', 'dela cruz', 'Male', 'jr'],
            ['College of Engineering', 'coe', 'BS Information Technology', 'bsit', 'maria', 'peña', 'Female', ''],
            ['College of Engineering', 'coe', 'BS Computer Science', 'bscs', 'pedro', 'santos', 'Male', 'III'],
            ['College of Agriculture', 'coa', 'BS Agriculture', 'bsa', 'ana', 'reyes', '', ''],
            // Duplicate in file (should be skipped)
            ['College of Engineering', 'coe', 'BS Information Technology', 'bsit', 'JUAN', 'DELA CRUZ', 'Male', 'jr'],
            // Invalid partial alumni name (First Name without Last Name -> should be flagged invalid)
            ['College of Agriculture', 'coa', 'BS Agriculture', 'bsa', 'IncompleteOnly', '', '', ''],
        ];

        $xlsxPath = $this->createTempSpreadsheet($rows, 'xlsx');

        // 1. Preview endpoint reports colleges, departments, alumni, duplicate, and invalid row accurately
        $previewRes = $this->invokeBatchUpload(
            'alumni/batches/2025/colleges/import/preview',
            $xlsxPath,
            'batch_2025.xlsx',
            $headUser,
            static fn (AlumniController $ctrl) => $ctrl->previewBatchCollegesImport(2025)
        );
        $this->assertSame(200, $this->statusOf($previewRes), $this->rawBodyOf($previewRes));
        $previewJson = $this->jsonOf($previewRes);
        $this->assertTrue($previewJson['success'] ?? false);
        $this->assertSame(4, (int) ($previewJson['counts']['alumni_rows'] ?? -1));
        $this->assertSame(2, (int) ($previewJson['counts']['new_colleges'] ?? -1));
        $this->assertSame(3, (int) ($previewJson['counts']['new_departments'] ?? -1));
        $this->assertSame(1, (int) ($previewJson['counts']['duplicate_rows'] ?? -1));
        $this->assertSame(1, (int) ($previewJson['counts']['invalid_rows'] ?? -1));

        // 2. First import persists colleges, departments, batch links, AND all 4 alumni rows
        $importRes1 = $this->invokeBatchUpload(
            'alumni/batches/2025/colleges/import',
            $xlsxPath,
            'batch_2025.xlsx',
            $headUser,
            static fn (AlumniController $ctrl) => $ctrl->importBatchColleges(2025)
        );
        $this->assertSame(200, $this->statusOf($importRes1), $this->rawBodyOf($importRes1));
        $importJson1 = $this->jsonOf($importRes1);
        $this->assertTrue($importJson1['success'] ?? false);
        $this->assertSame(2, (int) ($importJson1['summary']['colleges_created'] ?? -1));
        $this->assertSame(3, (int) ($importJson1['summary']['departments_created'] ?? -1));
        $this->assertSame(4, (int) ($importJson1['summary']['alumni_created'] ?? -1));
        $this->assertSame(0, (int) ($importJson1['summary']['alumni_reused'] ?? -1));

        $alumniRows = $this->db->table('alumni')
            ->where('"GraduationYear"', 2025)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
        $this->assertCount(4, $alumniRows, 'All 4 valid alumni rows must be persisted in the alumni table.');
        $this->assertSame('Juan', $alumniRows[0]['FirstName']);
        $this->assertSame('DELA CRUZ', $alumniRows[0]['LastName']);
        $this->assertSame('Jr.', $alumniRows[0]['suffix']);
        $this->assertSame('Male', $alumniRows[0]['sex']);
        $this->assertSame('pending', $alumniRows[0]['Status']);
        $this->assertNull($alumniRows[0]['Email']);

        $this->assertSame('Maria', $alumniRows[1]['FirstName']);
        $this->assertSame('PEÑA', $alumniRows[1]['LastName']);
        $this->assertSame('Female', $alumniRows[1]['sex']);

        // 3. Verify batchStructure endpoint immediately reflects the imported alumni counts
        $structRes = $this->withSession(['auth_user' => $headUser])->get('alumni/batches/2025/structure');
        $this->assertSame(200, $this->statusOf($structRes), $this->rawBodyOf($structRes));
        $structJson = $this->jsonOf($structRes);
        $this->assertSame(2, (int) ($structJson['counts']['colleges'] ?? -1));
        $this->assertSame(3, (int) ($structJson['counts']['departments'] ?? -1));
        $this->assertSame(4, (int) ($structJson['counts']['alumni'] ?? -1));

        // 4. Simulate one alumnus registering an email, then re-import the exact same Excel file -> 0 duplicates created
        $this->db->table('alumni')->where('id', (int) $alumniRows[0]['id'])->update([
            'Email'  => 'juan.delacruz@ustp.edu.ph',
            'Status' => 'active',
        ]);

        $importRes2 = $this->invokeBatchUpload(
            'alumni/batches/2025/colleges/import',
            $xlsxPath,
            'batch_2025.xlsx',
            $headUser,
            static fn (AlumniController $ctrl) => $ctrl->importBatchColleges(2025)
        );
        $this->assertSame(200, $this->statusOf($importRes2), $this->rawBodyOf($importRes2));
        $importJson2 = $this->jsonOf($importRes2);
        $this->assertSame(0, (int) ($importJson2['summary']['colleges_created'] ?? -1));
        $this->assertSame(2, (int) ($importJson2['summary']['colleges_reused'] ?? -1));
        $this->assertSame(0, (int) ($importJson2['summary']['departments_created'] ?? -1));
        $this->assertSame(3, (int) ($importJson2['summary']['departments_reused'] ?? -1));
        $this->assertSame(0, (int) ($importJson2['summary']['alumni_created'] ?? -1));
        $this->assertSame(4, (int) ($importJson2['summary']['alumni_reused'] ?? -1));

        $finalCount = (int) $this->db->table('alumni')->where('"GraduationYear"', 2025)->countAllResults();
        $this->assertSame(4, $finalCount, 'Re-importing the same file must not create duplicate alumni rows.');
    }

    public function testHeadAdminCollegeDepartmentsExcelImportPersistsDepartmentsAndAlumniIdempotently(): void
    {
        $campusId = $this->seedCampus('Claveria', 'USTP-C', 'head.dept@ustp.edu.ph');
        $collegeId = $this->seedCollege($campusId, 'College of Computing', 'CC');
        $headId = $this->seedUserAccount([
            'First_Name' => 'Joshua',
            'Last_Name'  => 'Admin',
            'Email'      => 'head.dept@ustp.edu.ph',
            'Role'       => 'head_admin',
            'Campus'     => $campusId,
        ]);
        $headUser = [
            'id'               => $headId,
            'first_name'       => 'Joshua',
            'last_name'        => 'Admin',
            'name'             => 'Joshua Admin',
            'email'            => 'head.dept@ustp.edu.ph',
            'role'             => 'head_admin',
            'campus'           => (string) $campusId,
            'college'          => '',
            'department'       => '',
            'account_id'       => null,
            'auth_provider'    => 'local',
            'authenticated_at' => time(),
        ];

        $this->db->table('alumni_batches')->insert([
            'GraduationYear' => 2026,
            'Campus_ID'      => $campusId,
        ]);

        $rows = [
            ['Department Name', 'Department Abbreviation', 'First Name', 'Last Name', 'Sex'],
            ['BS Information Technology', 'BSIT', 'Carlo', 'Bautista', 'Male'],
            ['BS Information Technology', 'BSIT', 'Sofia', 'Ramos', 'Female'],
            ['BS Data Science', 'BSDS', 'Liza', 'Villanueva', 'Female'],
        ];
        $xlsxPath = $this->createTempSpreadsheet($rows, 'xlsx');

        $importRes1 = $this->invokeBatchUpload(
            "alumni/batches/2026/colleges/{$collegeId}/departments/import",
            $xlsxPath,
            'depts_2026.xlsx',
            $headUser,
            static fn (AlumniController $ctrl) => $ctrl->importBatchDepartments(2026, $collegeId)
        );
        $this->assertSame(200, $this->statusOf($importRes1), $this->rawBodyOf($importRes1));
        $importJson1 = $this->jsonOf($importRes1);
        $this->assertTrue($importJson1['success'] ?? false);
        $this->assertSame(2, (int) ($importJson1['summary']['departments_created'] ?? -1));
        $this->assertSame(3, (int) ($importJson1['summary']['alumni_created'] ?? -1));
        $this->assertSame(0, (int) ($importJson1['summary']['alumni_reused'] ?? -1));

        $alumniRows = $this->db->table('alumni')
            ->where('"GraduationYear"', 2026)
            ->where('"College_ID"', $collegeId)
            ->get()
            ->getResultArray();
        $this->assertCount(3, $alumniRows, 'All 3 alumni rows under the selected college must be persisted.');

        // Re-import after an alumnus registers an email -> must reuse all 3 without duplicating
        $this->db->table('alumni')->where('id', (int) $alumniRows[0]['id'])->update([
            'Email'  => 'carlo.bautista@ustp.edu.ph',
            'Status' => 'active',
        ]);

        $importRes2 = $this->invokeBatchUpload(
            "alumni/batches/2026/colleges/{$collegeId}/departments/import",
            $xlsxPath,
            'depts_2026.xlsx',
            $headUser,
            static fn (AlumniController $ctrl) => $ctrl->importBatchDepartments(2026, $collegeId)
        );
        $this->assertSame(200, $this->statusOf($importRes2), $this->rawBodyOf($importRes2));
        $importJson2 = $this->jsonOf($importRes2);
        $this->assertSame(0, (int) ($importJson2['summary']['alumni_created'] ?? -1));
        $this->assertSame(3, (int) ($importJson2['summary']['alumni_reused'] ?? -1));
        $this->assertSame(3, (int) $this->db->table('alumni')->where('"GraduationYear"', 2026)->countAllResults());
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function createTempSpreadsheet(array $rows, string $format = 'xlsx'): string
    {
        $tpl = (new BatchStructureImportService())->buildTemplate($rows, $format);
        $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'batch_import_test_' . bin2hex(random_bytes(4)) . '.' . $tpl['ext'];
        file_put_contents($path, $tpl['content']);
        $this->tempFilesToCleanup[] = $path;

        return $path;
    }

    /**
     * @param array<string, mixed>                     $authUser
     * @param callable(AlumniController): mixed        $callback
     */
    private function invokeBatchUpload(
        string $routePath,
        string $filePath,
        string $originalFilename,
        array $authUser,
        callable $callback
    ): \CodeIgniter\HTTP\ResponseInterface {
        $uploaded = new TestUploadedFile(
            $filePath,
            $originalFilename,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            filesize($filePath) ?: 128,
            UPLOAD_ERR_OK
        );

        session()->set('auth_user', $authUser);

        $appConfig = new AppConfig();
        $uri = new SiteURI($appConfig, $routePath);
        $request = new IncomingRequest($appConfig, $uri, null, new UserAgent());
        $request->setMethod('POST');

        $collection = new FileCollection();
        $ref = new \ReflectionProperty(FileCollection::class, 'files');
        $ref->setValue($collection, ['file' => $uploaded]);

        $reqFilesProp = new \ReflectionProperty(IncomingRequest::class, 'files');
        $reqFilesProp->setValue($request, $collection);

        $response = Services::response(null, false);
        $controller = new AlumniController();
        $controller->initController($request, $response, Services::logger());

        return $callback($controller);
    }
}
