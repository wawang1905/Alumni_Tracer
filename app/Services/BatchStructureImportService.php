<?php

namespace App\Services;

use App\Models\AlumniModel;
use App\Models\CollegeModel;
use App\Models\DepartmentModel;
use CodeIgniter\HTTP\Files\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Csv;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Handles CSV / Excel (.xlsx, .xls) parsing, validation, preview, template generation,
 * and transaction-safe imports for:
 *  1. Batch Colleges + Departments
 *  2. Departments under a single verified College
 */
class BatchStructureImportService
{
    public const MAX_FILE_SIZE_BYTES = 5242880; // 5 MB
    public const MAX_IMPORT_ROWS = 2000;
    private const ALLOWED_EXTENSIONS = ['csv', 'xlsx', 'xls'];

    /**
     * Validate and read spreadsheet/CSV rows into a normalized 2D string array.
     *
     * @return array{ok: bool, error?: string, rows?: array<int, array<int, string>>}
     */
    public function parseUploadedFile(?UploadedFile $file): array
    {
        if ($file === null || ! $file->isValid()) {
            return ['ok' => false, 'error' => 'Please select a valid CSV or Excel (.xlsx, .xls) file to upload.'];
        }

        if ($file->getSize() <= 0) {
            return ['ok' => false, 'error' => 'The uploaded file is empty.'];
        }

        if ($file->getSize() > self::MAX_FILE_SIZE_BYTES) {
            return ['ok' => false, 'error' => 'File size exceeds the 5 MB limit.'];
        }

        $ext = strtolower((string) $file->getClientExtension());
        if (! in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            return ['ok' => false, 'error' => 'Unsupported file type. Please upload a .csv, .xlsx, or .xls file.'];
        }

        $tempPath = $file->getTempName();
        if (! is_file($tempPath) || ! is_readable($tempPath)) {
            return ['ok' => false, 'error' => 'Unable to read the uploaded file.'];
        }

        // Verify actual file content matches extension
        if ($ext === 'xlsx') {
            $magic = file_get_contents($tempPath, false, null, 0, 4);
            if ($magic !== "PK\x03\x04") {
                return ['ok' => false, 'error' => 'Invalid .xlsx file content. Please upload a genuine Excel file.'];
            }
        }

        try {
            $reader = IOFactory::createReaderForFile($tempPath);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($tempPath);
            $sheet = $spreadsheet->getActiveSheet();
            $rawRows = $sheet->toArray('', true, false, false);
        } catch (\Throwable $e) {
            log_message('warning', 'BatchStructureImportService parse failed: {msg}', ['msg' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'Could not parse the uploaded file. Make sure it is a valid CSV or Excel spreadsheet.'];
        }

        $rows = [];
        foreach ($rawRows as $rawRow) {
            if (! is_array($rawRow)) {
                continue;
            }
            $normalizedRow = array_map(static fn ($cell): string => trim((string) ($cell ?? '')), $rawRow);
            $hasValue = false;
            foreach ($normalizedRow as $cell) {
                if ($cell !== '') {
                    $hasValue = true;
                    break;
                }
            }
            if ($hasValue) {
                $rows[] = $normalizedRow;
            }
            if (count($rows) > self::MAX_IMPORT_ROWS + 1) {
                return ['ok' => false, 'error' => 'File exceeds the maximum of ' . self::MAX_IMPORT_ROWS . ' rows per import.'];
            }
        }

        if (count($rows) < 2) {
            return ['ok' => false, 'error' => 'The file must include a header row and at least one data row.'];
        }

        return ['ok' => true, 'rows' => $rows];
    }

    /**
     * Analyze and preview Colleges + Departments rows against the campus's existing records.
     *
     * @param array<int, array<int, string>> $rows
     * @return array<string, mixed>
     */
    public function analyzeCollegesAndDepartments(array $rows, int $campusId): array
    {
        $headers = array_map([$this, 'normalizeHeader'], $rows[0] ?? []);
        $colNameIdx = $this->findColumnIndex($headers, ['college name', 'college', 'collegename']);
        $colAbbrIdx = $this->findColumnIndex($headers, ['college abbreviation', 'college abbr', 'college code', 'collegeabbreviation']);
        $deptNameIdx = $this->findColumnIndex($headers, ['department name', 'department', 'course', 'program', 'departmentname']);
        $deptAbbrIdx = $this->findColumnIndex($headers, ['department abbreviation', 'department abbr', 'department code', 'dept abbreviation', 'dept abbr', 'departmentabbreviation']);
        $firstNameIdx = $this->findColumnIndex($headers, ['first name', 'firstname', 'given name']);
        $lastNameIdx = $this->findColumnIndex($headers, ['last name', 'lastname', 'surname', 'family name']);
        $suffixIdx = $this->findColumnIndex($headers, ['suffix', 'name suffix']);
        $sexIdx = $this->findColumnIndex($headers, ['sex', 'gender']);

        if ($colNameIdx === null) {
            return [
                'ok' => false,
                'error' => 'Missing required column "College Name". Please use the downloadable sample template.',
            ];
        }

        $collegeModel = new CollegeModel();
        $departmentModel = new DepartmentModel();

        $existingCollegesByKey = [];
        foreach ($collegeModel->findByCampusId($campusId) as $cRow) {
            $key = $this->normalizeName((string) ($cRow['College_Name'] ?? ''));
            if ($key !== '') {
                $existingCollegesByKey[$key] = $cRow;
            }
        }

        $existingDeptsByCollegeAndKey = [];
        foreach ($departmentModel->findByCampusId($campusId) as $dRow) {
            $cid = (int) ($dRow['College_ID'] ?? 0);
            $dKey = $this->normalizeName((string) ($dRow['Department_Name'] ?? ''));
            if ($cid > 0 && $dKey !== '') {
                $existingDeptsByCollegeAndKey[$cid][$dKey] = $dRow;
            }
        }

        $groupedColleges = [];
        $alumniEntries = [];
        $seenDeptInCollege = [];
        $seenPairKeys = [];
        $rowResults = [];
        $counts = [
            'total_rows'          => 0,
            'valid_rows'          => 0,
            'invalid_rows'        => 0,
            'duplicate_rows'      => 0,
            'new_colleges'        => 0,
            'existing_colleges'   => 0,
            'new_departments'     => 0,
            'existing_departments'=> 0,
            'alumni_rows'         => 0,
        ];

        for ($i = 1; $i < count($rows); $i++) {
            $rowNumber = $i + 1;
            $row = $rows[$i];
            $counts['total_rows']++;

            $collegeName = trim((string) ($row[$colNameIdx] ?? ''));
            $collegeAbbr = $colAbbrIdx !== null ? trim((string) ($row[$colAbbrIdx] ?? '')) : '';
            $deptName = $deptNameIdx !== null ? trim((string) ($row[$deptNameIdx] ?? '')) : '';
            $deptAbbr = $deptAbbrIdx !== null ? trim((string) ($row[$deptAbbrIdx] ?? '')) : '';
            $firstName = $firstNameIdx !== null ? trim((string) ($row[$firstNameIdx] ?? '')) : '';
            $lastName = $lastNameIdx !== null ? trim((string) ($row[$lastNameIdx] ?? '')) : '';
            $rawSuffix = $suffixIdx !== null ? trim((string) ($row[$suffixIdx] ?? '')) : '';
            $normalizedSex = $sexIdx !== null ? AnalyticsService::normalizeOptionalSexInput((string) ($row[$sexIdx] ?? '')) : null;
            $hasAnyAlumniName = ($firstName !== '' || $lastName !== '');
            $hasAlumniName = ($firstName !== '' && $lastName !== '');
            $normalizedSuffix = null;

            $errors = [];
            if ($collegeName === '') {
                $errors[] = 'College Name is required.';
            } elseif (mb_strlen($collegeName) > 150) {
                $errors[] = 'College Name exceeds 150 characters.';
            }
            if (mb_strlen($collegeAbbr) > 20) {
                $errors[] = 'College Abbreviation exceeds 20 characters.';
            }
            if ($deptName !== '' && mb_strlen($deptName) > 150) {
                $errors[] = 'Department Name exceeds 150 characters.';
            }
            if (mb_strlen($deptAbbr) > 20) {
                $errors[] = 'Department Abbreviation exceeds 20 characters.';
            }
            if ($hasAnyAlumniName && ! $hasAlumniName) {
                $errors[] = 'Both First Name and Last Name are required when including an alumni record.';
            } else {
                if (mb_strlen($firstName) > 100) {
                    $errors[] = 'First Name exceeds 100 characters.';
                }
                if (mb_strlen($lastName) > 100) {
                    $errors[] = 'Last Name exceeds 100 characters.';
                }
                if ($hasAlumniName && $rawSuffix !== '') {
                    $suffixCheck = AlumniModel::normalizeSuffix($rawSuffix);
                    if (! ($suffixCheck['ok'] ?? false)) {
                        $errors[] = (string) ($suffixCheck['error'] ?? 'Invalid Suffix value.');
                    } else {
                        $normalizedSuffix = $suffixCheck['value'];
                    }
                }
            }

            if ($errors !== []) {
                $counts['invalid_rows']++;
                $rowResults[] = [
                    'row'                  => $rowNumber,
                    'collegeName'          => $collegeName,
                    'collegeAbbreviation'  => $collegeAbbr,
                    'departmentName'       => $deptName,
                    'departmentAbbreviation' => $deptAbbr,
                    'alumniName'           => trim($firstName . ' ' . $lastName),
                    'status'               => 'invalid',
                    'message'              => implode(' ', $errors),
                ];
                continue;
            }

            $cKey = $this->normalizeName($collegeName);
            $dKey = $deptName !== '' ? $this->normalizeName($deptName) : '';
            $pairKey = $hasAlumniName
                ? ($cKey . '|' . $dKey . '|' . $this->normalizeName($firstName) . '|' . $this->normalizeName($lastName))
                : ($cKey . '|' . $dKey);

            if (($dKey !== '' || $hasAlumniName) && isset($seenPairKeys[$pairKey])) {
                $counts['duplicate_rows']++;
                $rowResults[] = [
                    'row'                  => $rowNumber,
                    'collegeName'          => $collegeName,
                    'collegeAbbreviation'  => $collegeAbbr,
                    'departmentName'       => $deptName,
                    'departmentAbbreviation' => $deptAbbr,
                    'alumniName'           => $hasAlumniName ? trim($firstName . ' ' . $lastName) : '',
                    'status'               => 'duplicate_in_file',
                    'message'              => $hasAlumniName
                        ? 'Duplicate alumni entry in this file (will be skipped).'
                        : 'Duplicate college/department pair in this file (will be skipped).',
                ];
                continue;
            }
            if ($dKey !== '' || $hasAlumniName) {
                $seenPairKeys[$pairKey] = true;
            }

            $existingCollege = $existingCollegesByKey[$cKey] ?? null;
            $collegeStatus = is_array($existingCollege) ? 'existing' : 'new';

            if (! isset($groupedColleges[$cKey])) {
                $groupedColleges[$cKey] = [
                    'collegeKey'          => $cKey,
                    'collegeName'         => is_array($existingCollege) ? (string) $existingCollege['College_Name'] : $collegeName,
                    'collegeAbbreviation' => is_array($existingCollege) ? (string) ($existingCollege['Abbreviation'] ?? '') : $collegeAbbr,
                    'collegeId'           => is_array($existingCollege) ? (int) $existingCollege['College_ID'] : null,
                    'status'              => $collegeStatus,
                    'departments'         => [],
                ];
                if ($collegeStatus === 'new') {
                    $counts['new_colleges']++;
                } else {
                    $counts['existing_colleges']++;
                }
            }

            $deptStatus = 'none';
            if ($dKey !== '') {
                $deptPairKey = $cKey . '|' . $dKey;
                $existingDept = is_array($existingCollege)
                    ? ($existingDeptsByCollegeAndKey[(int) $existingCollege['College_ID']][$dKey] ?? null)
                    : null;
                $deptStatus = is_array($existingDept) ? 'existing' : 'new';
                if (! isset($seenDeptInCollege[$deptPairKey])) {
                    $seenDeptInCollege[$deptPairKey] = true;
                    $groupedColleges[$cKey]['departments'][] = [
                        'departmentKey'          => $dKey,
                        'departmentName'         => is_array($existingDept) ? (string) $existingDept['Department_Name'] : $deptName,
                        'departmentAbbreviation' => is_array($existingDept) ? (string) ($existingDept['Abbreviation'] ?? '') : $deptAbbr,
                        'departmentId'           => is_array($existingDept) ? (int) $existingDept['Department_ID'] : null,
                        'status'                 => $deptStatus,
                    ];
                    if ($deptStatus === 'new') {
                        $counts['new_departments']++;
                    } else {
                        $counts['existing_departments']++;
                    }
                }
            }

            if ($hasAlumniName) {
                $alumniEntries[] = [
                    'collegeKey'    => $cKey,
                    'departmentKey' => $dKey,
                    'firstName'     => $firstName,
                    'lastName'      => $lastName,
                    'suffix'        => $normalizedSuffix,
                    'sex'           => $normalizedSex,
                ];
                $counts['alumni_rows']++;
            }

            $counts['valid_rows']++;
            $statusLabel = ($collegeStatus === 'existing' && ($deptStatus === 'existing' || $deptStatus === 'none') && ! $hasAlumniName)
                ? 'existing'
                : 'new';

            $rowResults[] = [
                'row'                    => $rowNumber,
                'collegeName'            => $collegeName,
                'collegeAbbreviation'    => $collegeAbbr,
                'departmentName'         => $deptName,
                'departmentAbbreviation' => $deptAbbr,
                'alumniName'             => $hasAlumniName ? trim($firstName . ' ' . $lastName) : '',
                'status'                 => $statusLabel,
                'message'                => $hasAlumniName
                    ? "Will import alumni ({$firstName} {$lastName}) and link college/department to this batch."
                    : ($statusLabel === 'existing'
                        ? 'Already exists in campus (will be linked to this batch without duplicating).'
                        : 'Will be created and linked to this batch.'),
            ];
        }

        return [
            'ok'       => true,
            'colleges' => array_values($groupedColleges),
            'alumni'   => $alumniEntries,
            'rows'     => $rowResults,
            'counts'   => $counts,
        ];
    }

    /**
     * Execute transaction-safe import of analyzed Colleges + Departments for a Batch.
     *
     * @param array<string, mixed> $analysis
     * @return array<string, mixed>
     */
    public function commitCollegesAndDepartments(array $analysis, int $campusId, int $graduationYear): array
    {
        $db = \Config\Database::connect();
        $collegeModel = new CollegeModel();
        $departmentModel = new DepartmentModel();
        $alumniModel = new AlumniModel();

        $summary = [
            'colleges_created'     => 0,
            'colleges_reused'      => 0,
            'departments_created'  => 0,
            'departments_reused'   => 0,
            'alumni_created'       => 0,
            'alumni_reused'        => 0,
            'invalid_rows'         => (int) ($analysis['counts']['invalid_rows'] ?? 0),
            'duplicate_rows'       => (int) ($analysis['counts']['duplicate_rows'] ?? 0),
        ];

        $resolvedCollegeIds = [];
        $resolvedDeptIds = [];

        $db->transBegin();
        try {
            foreach ($analysis['colleges'] as $cItem) {
                $collegeId = $cItem['collegeId'];
                $standardizedCollegeName = \App\Services\TextStandardizer::toTitleCase((string) $cItem['collegeName'], true);
                if ($collegeId === null || $collegeId <= 0) {
                    $existing = $collegeModel
                        ->where('Campus_ID', $campusId)
                        ->where('LOWER("College_Name")', mb_strtolower($standardizedCollegeName, 'UTF-8'))
                        ->first();
                    if (is_array($existing)) {
                        $collegeId = (int) $existing['College_ID'];
                        $summary['colleges_reused']++;
                    } else {
                        $insertedCollegeId = $collegeModel->insert([
                            'Campus_ID'    => $campusId,
                            'College_Name' => $standardizedCollegeName,
                            'Abbreviation' => \App\Services\TextStandardizer::toUppercaseCode((string) $cItem['collegeAbbreviation']),
                        ]);
                        if ($insertedCollegeId === false || (int) $insertedCollegeId <= 0) {
                            $errs = $collegeModel->errors();
                            $errText = $errs !== [] ? implode('; ', $errs) : 'Unknown database error';
                            throw new \RuntimeException('Failed to insert college "' . $standardizedCollegeName . '": ' . $errText);
                        }
                        $collegeId = (int) $insertedCollegeId;
                        $summary['colleges_created']++;
                    }
                } else {
                    $summary['colleges_reused']++;
                }

                $cKey = $cItem['collegeKey'] ?? $this->normalizeName((string) $cItem['collegeName']);
                $resolvedCollegeIds[$cKey] = $collegeId;

                // Link college to batch (idempotent)
                $this->linkBatchCollege($db, $campusId, $graduationYear, $collegeId);

                foreach ($cItem['departments'] as $dItem) {
                    $deptId = $dItem['departmentId'];
                    $standardizedDeptName = \App\Services\TextStandardizer::toTitleCase((string) $dItem['departmentName'], true);
                    if ($deptId === null || $deptId <= 0) {
                        $existingDept = $departmentModel
                            ->where('Campus_ID', $campusId)
                            ->where('College_ID', $collegeId)
                            ->where('LOWER("Department_Name")', mb_strtolower($standardizedDeptName, 'UTF-8'))
                            ->first();
                        if (is_array($existingDept)) {
                            $deptId = (int) $existingDept['Department_ID'];
                            $summary['departments_reused']++;
                        } else {
                            $insertedDeptId = $departmentModel->insert([
                                'Campus_ID'        => $campusId,
                                'College_ID'       => $collegeId,
                                'Department_Name'  => $standardizedDeptName,
                                'Abbreviation'     => \App\Services\TextStandardizer::toUppercaseCode((string) $dItem['departmentAbbreviation']),
                                'Coordinator_Name' => '',
                            ]);
                            if ($insertedDeptId === false || (int) $insertedDeptId <= 0) {
                                $errs = $departmentModel->errors();
                                $errText = $errs !== [] ? implode('; ', $errs) : 'Unknown database error';
                                throw new \RuntimeException('Failed to insert department "' . $standardizedDeptName . '": ' . $errText);
                            }
                            $deptId = (int) $insertedDeptId;
                            $summary['departments_created']++;
                        }
                    } else {
                        $summary['departments_reused']++;
                    }

                    $dKey = $dItem['departmentKey'] ?? $this->normalizeName((string) $dItem['departmentName']);
                    $resolvedDeptIds[$cKey . '|' . $dKey] = $deptId;

                    $this->linkBatchDepartment($db, $graduationYear, $collegeId, $deptId);
                }
            }

            // Automatically import Alumni records included in the same file (email skipped for registration)
            $alumniItems = is_array($analysis['alumni'] ?? null) ? $analysis['alumni'] : [];
            if ($alumniItems !== [] && $resolvedCollegeIds !== []) {
                $existingAlumniKeys = $this->loadExistingAlumniKeysForBatch(
                    $db,
                    $graduationYear,
                    array_values(array_unique(array_filter($resolvedCollegeIds, static fn (int $id): bool => $id > 0)))
                );
                $includeSuffix = AlumniModel::hasSuffixColumn();
                $yearStr = (string) $graduationYear;
                $alumniToInsert = [];

                foreach ($alumniItems as $aItem) {
                    $cId = (int) ($resolvedCollegeIds[$aItem['collegeKey']] ?? 0);
                    $dKey = (string) ($aItem['departmentKey'] ?? '');
                    $dId = $dKey !== '' ? (int) ($resolvedDeptIds[$aItem['collegeKey'] . '|' . $dKey] ?? 0) : 0;
                    if ($cId <= 0) {
                        continue;
                    }
                    $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($aItem['firstName'] ?? ''));
                    $lastName = \App\Services\TextStandardizer::toAlumniSurname((string) ($aItem['lastName'] ?? ''));
                    if ($firstName === '' || $lastName === '') {
                        continue;
                    }

                    $dupKey = $this->buildAlumniDuplicateKey($firstName, $lastName, $cId, $dId > 0 ? $dId : null);
                    if (isset($existingAlumniKeys[$dupKey])) {
                        $summary['alumni_reused']++;
                        continue;
                    }
                    $existingAlumniKeys[$dupKey] = true;

                    $alumniRow = [
                        'alumni_id'      => null,
                        'FirstName'      => $firstName,
                        'LastName'       => $lastName,
                        'Email'          => null,
                        'GraduationYear' => $yearStr,
                        'Status'         => 'pending',
                        'College_ID'     => $cId,
                        'Department_ID'  => $dId > 0 ? $dId : null,
                        'sex'            => ! empty($aItem['sex']) ? $aItem['sex'] : null,
                    ];
                    if ($includeSuffix) {
                        $alumniRow['suffix'] = $aItem['suffix'] ?? null;
                    }
                    $alumniToInsert[] = $alumniRow;
                }

                if ($alumniToInsert !== []) {
                    $insertedAlumni = $alumniModel->insertBatch($alumniToInsert);
                    if ($insertedAlumni === false) {
                        $errs = $alumniModel->errors();
                        $errText = $errs !== [] ? implode('; ', $errs) : 'Unknown validation or database error';
                        throw new \RuntimeException('Failed to insert imported alumni records: ' . $errText);
                    }
                    $summary['alumni_created'] += count($alumniToInsert);
                }
            }

            if ($db->transStatus() === false) {
                $db->transRollback();
                throw new \RuntimeException('Transaction failed while importing colleges and departments.');
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }

        return $summary;
    }

    /**
     * Analyze and preview Departments-only rows restricted strictly to one verified College.
     *
     * @param array<int, array<int, string>> $rows
     * @return array<string, mixed>
     */
    public function analyzeDepartmentsForCollege(array $rows, int $campusId, int $collegeId): array
    {
        $headers = array_map([$this, 'normalizeHeader'], $rows[0] ?? []);
        $deptNameIdx = $this->findColumnIndex($headers, ['department name', 'department', 'course', 'program', 'departmentname']);
        $deptAbbrIdx = $this->findColumnIndex($headers, ['department abbreviation', 'department abbr', 'department code', 'abbreviation', 'abbr', 'code', 'departmentabbreviation']);
        $firstNameIdx = $this->findColumnIndex($headers, ['first name', 'firstname', 'given name']);
        $lastNameIdx = $this->findColumnIndex($headers, ['last name', 'lastname', 'surname', 'family name']);
        $suffixIdx = $this->findColumnIndex($headers, ['suffix', 'name suffix']);
        $sexIdx = $this->findColumnIndex($headers, ['sex', 'gender']);

        if ($deptNameIdx === null) {
            return [
                'ok' => false,
                'error' => 'Missing required column "Department Name". Please use the downloadable department template.',
            ];
        }

        $departmentModel = new DepartmentModel();
        $existingByKey = [];
        foreach ($departmentModel->where('Campus_ID', $campusId)->where('College_ID', $collegeId)->findAll() as $dRow) {
            $key = $this->normalizeName((string) ($dRow['Department_Name'] ?? ''));
            if ($key !== '') {
                $existingByKey[$key] = $dRow;
            }
        }

        $departments = [];
        $alumniEntries = [];
        $seenDeptKeys = [];
        $seenKeys = [];
        $rowResults = [];
        $counts = [
            'total_rows'           => 0,
            'valid_rows'           => 0,
            'invalid_rows'         => 0,
            'duplicate_rows'       => 0,
            'new_departments'      => 0,
            'existing_departments' => 0,
            'alumni_rows'          => 0,
        ];

        for ($i = 1; $i < count($rows); $i++) {
            $rowNumber = $i + 1;
            $row = $rows[$i];
            $counts['total_rows']++;

            $deptName = trim((string) ($row[$deptNameIdx] ?? ''));
            $deptAbbr = $deptAbbrIdx !== null ? trim((string) ($row[$deptAbbrIdx] ?? '')) : '';
            $firstName = $firstNameIdx !== null ? trim((string) ($row[$firstNameIdx] ?? '')) : '';
            $lastName = $lastNameIdx !== null ? trim((string) ($row[$lastNameIdx] ?? '')) : '';
            $rawSuffix = $suffixIdx !== null ? trim((string) ($row[$suffixIdx] ?? '')) : '';
            $normalizedSex = $sexIdx !== null ? AnalyticsService::normalizeOptionalSexInput((string) ($row[$sexIdx] ?? '')) : null;
            $hasAnyAlumniName = ($firstName !== '' || $lastName !== '');
            $hasAlumniName = ($firstName !== '' && $lastName !== '');
            $normalizedSuffix = null;

            $errors = [];
            if ($deptName === '') {
                $errors[] = 'Department Name is required.';
            } elseif (mb_strlen($deptName) > 150) {
                $errors[] = 'Department Name exceeds 150 characters.';
            }
            if (mb_strlen($deptAbbr) > 20) {
                $errors[] = 'Department Abbreviation exceeds 20 characters.';
            }
            if ($hasAnyAlumniName && ! $hasAlumniName) {
                $errors[] = 'Both First Name and Last Name are required when including an alumni record.';
            } else {
                if (mb_strlen($firstName) > 100) {
                    $errors[] = 'First Name exceeds 100 characters.';
                }
                if (mb_strlen($lastName) > 100) {
                    $errors[] = 'Last Name exceeds 100 characters.';
                }
                if ($hasAlumniName && $rawSuffix !== '') {
                    $suffixCheck = AlumniModel::normalizeSuffix($rawSuffix);
                    if (! ($suffixCheck['ok'] ?? false)) {
                        $errors[] = (string) ($suffixCheck['error'] ?? 'Invalid Suffix value.');
                    } else {
                        $normalizedSuffix = $suffixCheck['value'];
                    }
                }
            }

            if ($errors !== []) {
                $counts['invalid_rows']++;
                $rowResults[] = [
                    'row'                    => $rowNumber,
                    'departmentName'         => $deptName,
                    'departmentAbbreviation' => $deptAbbr,
                    'alumniName'             => trim($firstName . ' ' . $lastName),
                    'status'                 => 'invalid',
                    'message'                => implode(' ', $errors),
                ];
                continue;
            }

            $dKey = $this->normalizeName($deptName);
            $key = $hasAlumniName ? ($dKey . '|' . $this->normalizeName($firstName) . '|' . $this->normalizeName($lastName)) : $dKey;
            if (isset($seenKeys[$key])) {
                $counts['duplicate_rows']++;
                $rowResults[] = [
                    'row'                    => $rowNumber,
                    'departmentName'         => $deptName,
                    'departmentAbbreviation' => $deptAbbr,
                    'alumniName'             => $hasAlumniName ? trim($firstName . ' ' . $lastName) : '',
                    'status'                 => 'duplicate_in_file',
                    'message'                => $hasAlumniName
                        ? 'Duplicate alumni entry in this file (will be skipped).'
                        : 'Duplicate department in this file (will be skipped).',
                ];
                continue;
            }
            $seenKeys[$key] = true;

            $existing = $existingByKey[$dKey] ?? null;
            $status = is_array($existing) ? 'existing' : 'new';
            if (! isset($seenDeptKeys[$dKey])) {
                $seenDeptKeys[$dKey] = true;
                if ($status === 'new') {
                    $counts['new_departments']++;
                } else {
                    $counts['existing_departments']++;
                }

                $departments[] = [
                    'departmentKey'          => $dKey,
                    'departmentName'         => is_array($existing) ? (string) $existing['Department_Name'] : $deptName,
                    'departmentAbbreviation' => is_array($existing) ? (string) ($existing['Abbreviation'] ?? '') : $deptAbbr,
                    'departmentId'           => is_array($existing) ? (int) $existing['Department_ID'] : null,
                    'status'                 => $status,
                ];
            }

            if ($hasAlumniName) {
                $alumniEntries[] = [
                    'departmentKey' => $dKey,
                    'firstName'     => $firstName,
                    'lastName'      => $lastName,
                    'suffix'        => $normalizedSuffix,
                    'sex'           => $normalizedSex,
                ];
                $counts['alumni_rows']++;
            }

            $counts['valid_rows']++;
            $rowResults[] = [
                'row'                    => $rowNumber,
                'departmentName'         => $deptName,
                'departmentAbbreviation' => $deptAbbr,
                'alumniName'             => $hasAlumniName ? trim($firstName . ' ' . $lastName) : '',
                'status'                 => $hasAlumniName ? 'new' : $status,
                'message'                => $hasAlumniName
                    ? "Will import alumni ({$firstName} {$lastName}) under this department and batch."
                    : ($status === 'existing'
                        ? 'Already exists under this college (will be linked to this batch).'
                        : 'Will be created under this college and linked to this batch.'),
            ];
        }

        return [
            'ok'          => true,
            'departments' => $departments,
            'alumni'      => $alumniEntries,
            'rows'        => $rowResults,
            'counts'      => $counts,
        ];
    }

    /**
     * Execute transaction-safe import of analyzed Departments under one verified College.
     *
     * @param array<string, mixed> $analysis
     * @return array<string, mixed>
     */
    public function commitDepartmentsForCollege(array $analysis, int $campusId, int $graduationYear, int $collegeId): array
    {
        $db = \Config\Database::connect();
        $departmentModel = new DepartmentModel();
        $alumniModel = new AlumniModel();

        $summary = [
            'departments_created' => 0,
            'departments_reused'  => 0,
            'alumni_created'      => 0,
            'alumni_reused'       => 0,
            'invalid_rows'        => (int) ($analysis['counts']['invalid_rows'] ?? 0),
            'duplicate_rows'      => (int) ($analysis['counts']['duplicate_rows'] ?? 0),
        ];

        $resolvedDeptIds = [];

        $db->transBegin();
        try {
            $this->linkBatchCollege($db, $campusId, $graduationYear, $collegeId);

            foreach ($analysis['departments'] as $dItem) {
                $deptId = $dItem['departmentId'];
                $standardizedDeptName = \App\Services\TextStandardizer::toTitleCase((string) $dItem['departmentName'], true);
                if ($deptId === null || $deptId <= 0) {
                    $existing = $departmentModel
                        ->where('Campus_ID', $campusId)
                        ->where('College_ID', $collegeId)
                        ->where('LOWER("Department_Name")', mb_strtolower($standardizedDeptName, 'UTF-8'))
                        ->first();
                    if (is_array($existing)) {
                        $deptId = (int) $existing['Department_ID'];
                        $summary['departments_reused']++;
                    } else {
                        $insertedDeptId = $departmentModel->insert([
                            'Campus_ID'        => $campusId,
                            'College_ID'       => $collegeId,
                            'Department_Name'  => $standardizedDeptName,
                            'Abbreviation'     => \App\Services\TextStandardizer::toUppercaseCode((string) $dItem['departmentAbbreviation']),
                            'Coordinator_Name' => '',
                        ]);
                        if ($insertedDeptId === false || (int) $insertedDeptId <= 0) {
                            $errs = $departmentModel->errors();
                            $errText = $errs !== [] ? implode('; ', $errs) : 'Unknown database error';
                            throw new \RuntimeException('Failed to insert department "' . $standardizedDeptName . '": ' . $errText);
                        }
                        $deptId = (int) $insertedDeptId;
                        $summary['departments_created']++;
                    }
                } else {
                    $summary['departments_reused']++;
                }

                $dKey = $dItem['departmentKey'] ?? $this->normalizeName((string) $dItem['departmentName']);
                $resolvedDeptIds[$dKey] = $deptId;

                $this->linkBatchDepartment($db, $graduationYear, $collegeId, $deptId);
            }

            // Automatically import Alumni records included in the file (email skipped for registration)
            $alumniItems = is_array($analysis['alumni'] ?? null) ? $analysis['alumni'] : [];
            if ($alumniItems !== []) {
                $existingAlumniKeys = $this->loadExistingAlumniKeysForBatch($db, $graduationYear, [$collegeId]);
                $includeSuffix = AlumniModel::hasSuffixColumn();
                $yearStr = (string) $graduationYear;
                $alumniToInsert = [];

                foreach ($alumniItems as $aItem) {
                    $dId = (int) ($resolvedDeptIds[$aItem['departmentKey']] ?? 0);
                    if ($dId <= 0) {
                        continue;
                    }
                    $firstName = \App\Services\TextStandardizer::toPersonTitleCase((string) ($aItem['firstName'] ?? ''));
                    $lastName = \App\Services\TextStandardizer::toAlumniSurname((string) ($aItem['lastName'] ?? ''));
                    if ($firstName === '' || $lastName === '') {
                        continue;
                    }

                    $dupKey = $this->buildAlumniDuplicateKey($firstName, $lastName, $collegeId, $dId);
                    if (isset($existingAlumniKeys[$dupKey])) {
                        $summary['alumni_reused']++;
                        continue;
                    }
                    $existingAlumniKeys[$dupKey] = true;

                    $alumniRow = [
                        'alumni_id'      => null,
                        'FirstName'      => $firstName,
                        'LastName'       => $lastName,
                        'Email'          => null,
                        'GraduationYear' => $yearStr,
                        'Status'         => 'pending',
                        'College_ID'     => $collegeId,
                        'Department_ID'  => $dId,
                        'sex'            => ! empty($aItem['sex']) ? $aItem['sex'] : null,
                    ];
                    if ($includeSuffix) {
                        $alumniRow['suffix'] = $aItem['suffix'] ?? null;
                    }
                    $alumniToInsert[] = $alumniRow;
                }

                if ($alumniToInsert !== []) {
                    $insertedAlumni = $alumniModel->insertBatch($alumniToInsert);
                    if ($insertedAlumni === false) {
                        $errs = $alumniModel->errors();
                        $errText = $errs !== [] ? implode('; ', $errs) : 'Unknown validation or database error';
                        throw new \RuntimeException('Failed to insert imported alumni records: ' . $errText);
                    }
                    $summary['alumni_created'] += count($alumniToInsert);
                }
            }

            if ($db->transStatus() === false) {
                $db->transRollback();
                throw new \RuntimeException('Transaction failed while importing departments.');
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }

        return $summary;
    }

    /**
     * Generate a downloadable CSV or XLSX template as binary string.
     *
     * @param array<int, array<int, string>> $rows
     * @return array{content: string, mime: string, ext: string}
     */
    public function buildTemplate(array $rows, string $format = 'xlsx'): array
    {
        $format = strtolower(trim($format)) === 'csv' ? 'csv' : 'xlsx';
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->fromArray($rows, null, 'A1');

        $stream = fopen('php://temp', 'r+');
        if ($format === 'csv') {
            $writer = new Csv($spreadsheet);
            $writer->save($stream);
            $mime = 'text/csv; charset=utf-8';
        } else {
            foreach (range('A', $sheet->getHighestColumn()) as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }
            $sheet->getStyle('A1:' . $sheet->getHighestColumn() . '1')->getFont()->setBold(true);
            $writer = new Xlsx($spreadsheet);
            $writer->save($stream);
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        }

        rewind($stream);
        $content = (string) stream_get_contents($stream);
        fclose($stream);

        return ['content' => $content, 'mime' => $mime, 'ext' => $format];
    }

    public function linkBatchCollege($db, int $campusId, int $graduationYear, int $collegeId): void
    {
        $exists = $db->table('alumni_batch_colleges')
            ->select('id')
            ->where('"Campus_ID"', $campusId)
            ->where('"GraduationYear"', $graduationYear)
            ->where('"College_ID"', $collegeId)
            ->get()
            ->getRowArray();

        if (! is_array($exists)) {
            $db->table('alumni_batch_colleges')->insert([
                'Campus_ID'      => $campusId,
                'GraduationYear' => $graduationYear,
                'College_ID'     => $collegeId,
            ]);
        }
    }

    public function linkBatchDepartment($db, int $graduationYear, int $collegeId, int $departmentId): void
    {
        $exists = $db->table('alumni_batch_departments')
            ->select('id')
            ->where('"GraduationYear"', $graduationYear)
            ->where('"Department_ID"', $departmentId)
            ->get()
            ->getRowArray();

        if (! is_array($exists)) {
            $db->table('alumni_batch_departments')->insert([
                'GraduationYear' => $graduationYear,
                'College_ID'     => $collegeId,
                'Department_ID'  => $departmentId,
            ]);
        }
    }

    /**
     * Preload existing alumni duplicate keys for a batch and set of colleges in a single query.
     *
     * @param list<int> $collegeIds
     * @return array<string, true>
     */
    private function loadExistingAlumniKeysForBatch($db, int $graduationYear, array $collegeIds): array
    {
        if ($collegeIds === []) {
            return [];
        }

        $rows = $db->table('alumni')
            ->select('"FirstName", "LastName", "College_ID", "Department_ID"')
            ->where('"GraduationYear"', $graduationYear)
            ->whereIn('"College_ID"', $collegeIds)
            ->get()
            ->getResultArray();

        $keys = [];
        foreach ($rows as $row) {
            $deptId = isset($row['Department_ID']) && (int) $row['Department_ID'] > 0
                ? (int) $row['Department_ID']
                : null;
            $key = $this->buildAlumniDuplicateKey(
                (string) ($row['FirstName'] ?? ''),
                (string) ($row['LastName'] ?? ''),
                (int) ($row['College_ID'] ?? 0),
                $deptId
            );
            $keys[$key] = true;
        }

        return $keys;
    }

    private function buildAlumniDuplicateKey(string $firstName, string $lastName, int $collegeId, ?int $departmentId): string
    {
        return implode('|', [
            $this->normalizeName($firstName),
            $this->normalizeName($lastName),
            (string) $collegeId,
            $departmentId !== null && $departmentId > 0 ? (string) $departmentId : 'null',
        ]);
    }

    private function normalizeHeader(string $header): string
    {
        $clean = mb_strtolower(trim(preg_replace('/[\x{FEFF}_\-]+/u', ' ', $header) ?? $header), 'UTF-8');
        return preg_replace('/\s+/', ' ', $clean) ?? $clean;
    }

    private function normalizeName(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value), 'UTF-8');
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, string> $candidates
     */
    private function findColumnIndex(array $headers, array $candidates): ?int
    {
        foreach ($candidates as $candidate) {
            $idx = array_search($candidate, $headers, true);
            if ($idx !== false) {
                return (int) $idx;
            }
        }
        return null;
    }
}
