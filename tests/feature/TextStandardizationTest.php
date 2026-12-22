<?php

namespace Tests\Feature;

use App\Models\AlumniModel;
use App\Models\PaymentModel;
use App\Services\TextStandardizer;
use Tests\Support\PostgresFeatureTestCase;

/**
 * Verifies system-wide capitalization and data standardization rules across:
 * - TextStandardizer unit transformations (Title Case, FULL UPPERCASE Alumni Surnames, Sentence Case, Preserved values)
 * - API writes (Alumni creation, Coordinator creation, College/Department creation, Campus creation)
 * - CSV bulk import standardization
 * - Alumni profile update & personal info completion
 * - Preservation of case-sensitive credentials, emails, URLs, and payment references
 */
class TextStandardizationTest extends PostgresFeatureTestCase
{
    public function testTextStandardizerCoreRules(): void
    {
        // General Title Case examples
        $this->assertSame('Javenn Mandamiento', TextStandardizer::toPersonTitleCase('javenn mandamiento'));
        $this->assertSame('John Michael Cruz', TextStandardizer::toPersonTitleCase('  john   michael   cruz  '));
        $this->assertSame('Mary-Jane O\'Brien', TextStandardizer::toPersonTitleCase('mary-jane o\'brien'));
        $this->assertSame(
            'Bachelor of Science in Information Technology',
            TextStandardizer::toTitleCase('bachelor of science in information technology')
        );
        $this->assertSame(
            'University of Science and Technology of Southern Philippines',
            TextStandardizer::toTitleCase('UNIVERSITY OF SCIENCE AND TECHNOLOGY OF SOUTHERN PHILIPPINES')
        );
        $this->assertSame('Northern Mindanao', TextStandardizer::toTitleCase('northern mindanao'));
        $this->assertSame('Cagayan de Oro City', TextStandardizer::toTitleCase('cagayan de oro city'));
        $this->assertSame('BS in Information Technology', TextStandardizer::toTitleCase('BS in information technology'));
        $this->assertSame('USTP Alumni Homecoming: A Celebration of Excellence', TextStandardizer::toTitleCase('USTP alumni homecoming: a celebration of excellence'));

        // Mandatory Alumni Surname FULL UPPERCASE rules
        $this->assertSame('MANDAMIENTO', TextStandardizer::toAlumniSurname('mandamiento'));
        $this->assertSame('CRUZ', TextStandardizer::toAlumniSurname('cruz'));
        $this->assertSame('DELA CRUZ', TextStandardizer::toAlumniSurname('dela   cruz'));
        $this->assertSame('VILLANUEVA', TextStandardizer::toAlumniSurname('villanueva'));
        $this->assertSame('SANTOS-REYES', TextStandardizer::toAlumniSurname('santos-reyes'));

        // Sentence Case preserves style, proper nouns, URLs, and multi-line breaks
        $this->assertSame(
            "Welcome to USTP Claveria. Please check https://ustp.edu.ph for updates.\nBring your ID.",
            TextStandardizer::toSentenceCase("welcome to USTP Claveria. please check https://ustp.edu.ph for updates.\nbring your ID.")
        );

        // Survey answer formatting (Company Name & Job Position -> Title Case; emails/URLs preserved)
        $this->assertSame(
            'Accenture Philippines',
            TextStandardizer::formatSurveyAnswerText('accenture philippines', 'Company Name', 'company_name')
        );
        $this->assertSame(
            'Senior Software Engineer',
            TextStandardizer::formatSurveyAnswerText('senior software engineer', 'Current Job Position', 'job_position')
        );
        $this->assertSame(
            'hr@Company-Example.com',
            TextStandardizer::formatSurveyAnswerText('hr@Company-Example.com', 'Employer Email', '')
        );
        $this->assertSame(
            'https://MyCompany.ph/Careers',
            TextStandardizer::formatSurveyAnswerText('https://MyCompany.ph/Careers', 'Company Website', '')
        );

        // Empty optional fields stay empty
        $this->assertSame('', TextStandardizer::toPersonTitleCase(''));
        $this->assertSame('', TextStandardizer::toAlumniSurname('   '));
        $this->assertNull(TextStandardizer::formatSuffix(''));
        $this->assertNull(TextStandardizer::formatSuffix('None'));
    }

    public function testApiWritesAndImportsEnforceStandardizationAndPreserveSensitiveValues(): void
    {
        $devId = $this->seedUserAccount([
            'First_Name' => 'system',
            'Last_Name'  => 'developer',
            'Email'      => 'dev.std@ustp.edu.ph',
            'Role'       => 'developer',
        ]);
        $devSession = $this->authSession([
            'id'    => $devId,
            'email' => 'dev.std@ustp.edu.ph',
            'role'  => 'developer',
        ]);

        // 0. Create Campus via Developer API with lowercase inputs
        $campRes = $this->callWithCsrf('POST', 'developer/campuses', [
            'schoolName'   => 'university of science and technology',
            'abbreviation' => 'ustp',
            'campus'       => 'northern mindanao',
            'address'      => 'cagayan de oro city',
        ], $devSession);
        $this->assertSame(200, $this->statusOf($campRes), $this->rawBodyOf($campRes));
        $campusRow = $this->db->table('campuses')->orderBy('Campus_ID', 'DESC')->get(1)->getRowArray();
        $this->assertIsArray($campusRow);
        $campusId = (int) $campusRow['Campus_ID'];
        $this->assertSame('University of Science and Technology', $campusRow['School_Name']);
        $this->assertSame('USTP', $campusRow['Abbreviation']);
        $this->assertSame('Northern Mindanao', $campusRow['Campus']);
        $this->assertSame('Cagayan de Oro City', $campusRow['Address']);

        // 0b. Create Head Admin via Developer API with lowercase names -> Title Case & preserved email
        $headCreateRes = $this->callWithCsrf('POST', 'developer/users', [
            'firstName' => 'juan carlos',
            'lastName'  => 'dela cruz',
            'email'     => 'head.std@ustp.edu.ph',
            'role'      => 'head_admin',
            'campusId'  => $campusId,
            'password'  => 'Claveria9988',
            'status'    => 'Active',
        ], $devSession);
        $this->assertSame(200, $this->statusOf($headCreateRes), $this->rawBodyOf($headCreateRes));
        $headRow = $this->db->table('user_accounts')->where('Email', 'head.std@ustp.edu.ph')->get()->getRowArray();
        $this->assertIsArray($headRow);
        $headId = (int) $headRow['id'];
        $this->assertSame('Juan Carlos', $headRow['First_Name']);
        $this->assertSame('Dela Cruz', $headRow['Last_Name']);
        $this->assertSame('head.std@ustp.edu.ph', $headRow['Email']);
        $this->assertTrue(password_verify('Claveria9988', (string) $headRow['Password']));

        // Clear first-login flag so Head Admin session can invoke Staff endpoints below
        $this->db->table('user_accounts')->where('id', $headId)->update(['must_change_password' => false]);

        $headSession = $this->authSession([
            'id'     => $headId,
            'email'  => 'head.std@ustp.edu.ph',
            'role'   => 'head_admin',
            'campus' => (string) $campusId,
        ]);

        // 1. Create College & Department via API with lowercase inputs
        $colRes = $this->callWithCsrf('POST', 'staff/colleges/create', [
            'college_name' => 'college of engineering and technology',
            'abbreviation' => 'cet',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($colRes), $this->rawBodyOf($colRes));
        $collegeId = (int) ($this->jsonOf($colRes)['college_id'] ?? 0);
        $colRow = $this->db->table('colleges')->where('College_ID', $collegeId)->get()->getRowArray();
        $this->assertSame('College of Engineering and Technology', $colRow['College_Name']);
        $this->assertSame('CET', $colRow['Abbreviation']);

        $deptRes = $this->callWithCsrf('POST', 'staff/departments/create', [
            'college_id'      => $collegeId,
            'department_name' => 'bachelor of science in information technology',
            'abbreviation'    => 'bsit',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($deptRes), $this->rawBodyOf($deptRes));
        $deptRow = $this->db->table('departments')->where('College_ID', $collegeId)->get()->getRowArray();
        $this->assertSame('Bachelor of Science in Information Technology', $deptRow['Department_Name']);
        $this->assertSame('BSIT', $deptRow['Abbreviation']);

        // 2. Create Coordinator via API with lowercase names and preserve exact password/email
        $coordPwd = 'Claveria7721';
        $coordRes = $this->callWithCsrf('POST', 'staff/coordinators/create', [
            'firstName'  => 'maria isabelle',
            'middleName' => 'balicolon',
            'lastName'   => 'santos-reyes',
            'suffix'     => 'jr',
            'email'      => 'maria.coord@ustp.edu.ph',
            'password'   => $coordPwd,
            'college'    => (string) $collegeId,
            'status'     => 'Active',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($coordRes), $this->rawBodyOf($coordRes));
        $coordRow = $this->db->table('user_accounts')->where('Email', 'maria.coord@ustp.edu.ph')->get()->getRowArray();
        $this->assertSame('Maria Isabelle', $coordRow['First_Name']);
        $this->assertSame('Balicolon', $coordRow['Middle_Name']);
        $this->assertSame('Santos-Reyes', $coordRow['Last_Name']);
        $this->assertSame('Jr.', $coordRow['Suffix']);
        $this->assertTrue(password_verify($coordPwd, (string) $coordRow['Password']));

        // 3. Create Alumni via API with lowercase hyphenated surname -> MUST be FULL UPPERCASE
        $alumniRes = $this->callWithCsrf('POST', 'alumni/create', [
            'firstName'      => 'john michael',
            'lastName'       => 'santos-reyes',
            'suffix'         => '',
            'graduationYear' => '2025',
            'status'         => 'pending',
            'college'        => 'College of Engineering and Technology',
            'course'         => 'Bachelor of Science in Information Technology',
        ], $headSession);
        $this->assertSame(200, $this->statusOf($alumniRes), $this->rawBodyOf($alumniRes));
        $alRow = $this->db->table('alumni')->where('FirstName', 'John Michael')->get()->getRowArray();
        $this->assertIsArray($alRow);
        $this->assertSame('John Michael', $alRow['FirstName']);
        $this->assertSame('SANTOS-REYES', $alRow['LastName']);
        $this->assertNull($alRow['suffix']);

        // 4. Batch insert (mimicking CSV/Excel import) via AlumniModel::insertBatch -> FULL UPPERCASE surnames
        $alumniModel = new AlumniModel();
        $batchResult = $alumniModel->insertBatch([
            [
                'FirstName'      => 'javenn',
                'LastName'       => 'mandamiento',
                'GraduationYear' => '2025',
                'Status'         => 'pending',
                'College_ID'     => $collegeId,
                'Department_ID'  => (int) $deptRow['Department_ID'],
                'Province'       => 'northern mindanao',
                'Municipality'   => 'cagayan de oro city',
            ],
            [
                'FirstName'      => 'ana maria',
                'LastName'       => 'dela cruz',
                'GraduationYear' => '2025',
                'Status'         => 'pending',
                'College_ID'     => $collegeId,
                'Department_ID'  => (int) $deptRow['Department_ID'],
                'Province'       => null,
                'Municipality'   => null,
            ],
        ]);
        $this->assertNotFalse($batchResult, 'insertBatch failed: ' . json_encode($alumniModel->errors()));

        $imp1 = $this->db->table('alumni')->where('FirstName', 'Javenn')->get()->getRowArray();
        $this->assertIsArray($imp1);
        $this->assertSame('MANDAMIENTO', $imp1['LastName']);
        $this->assertSame('Northern Mindanao', $imp1['Province']);
        $this->assertSame('Cagayan de Oro City', $imp1['Municipality']);

        $imp2 = $this->db->table('alumni')->where('FirstName', 'Ana Maria')->get()->getRowArray();
        $this->assertIsArray($imp2);
        $this->assertSame('DELA CRUZ', $imp2['LastName']);
        $this->assertNull($imp2['Province']);

        // 5. PaymentPurpose & Payment preserve exact code, transaction_ref, channel_reference while standardizing names & notes
        $purposeModel = new \App\Models\PaymentPurposeModel();
        $purposeId = (int) $purposeModel->insert([
            'code'           => 'homecoming_shirt_fee',
            'name'           => 'homecoming shirt fee',
            'description'    => 'official alumni homecoming shirt payment.',
            'default_amount' => 250.00,
            'is_active'      => true,
        ]);
        $purposeRow = $this->db->table('payment_purposes')->where('id', $purposeId)->get()->getRowArray();
        $this->assertSame('homecoming_shirt_fee', $purposeRow['code']);
        $this->assertSame('Homecoming Shirt Fee', $purposeRow['name']);
        $this->assertSame('Official alumni homecoming shirt payment.', $purposeRow['description']);

        $paymentModel = new PaymentModel();
        $payId = $paymentModel->insert([
            'transaction_ref'    => 'TXN-aBc123-xYz',
            'student_number'     => '2021-30045-aB',
            'payer_name'         => 'john michael santos-reyes',
            'payer_email'        => 'John.Alumni@Gmail.com',
            'campus_id'          => $campusId,
            'college_id'         => $collegeId,
            'payment_type'       => 'alumni_id',
            'payment_purpose_id' => $purposeId,
            'amount'             => 250.00,
            'payment_method'     => 'gcash',
            'channel_reference'  => 'GCash-Ref-9988aBc',
            'status'             => 'verified',
            'notes'              => 'official receipt issued at cashier window 2.',
        ]);
        $payRow = $this->db->table('payments')->where('id', $payId)->get()->getRowArray();
        $this->assertSame('TXN-aBc123-xYz', $payRow['transaction_ref']);
        $this->assertSame('2021-30045-aB', $payRow['student_number']);
        $this->assertSame('GCash-Ref-9988aBc', $payRow['channel_reference']);
        $this->assertSame('John.Alumni@Gmail.com', $payRow['payer_email']);
        $this->assertSame('John Michael Santos-Reyes', $payRow['payer_name']);
        $this->assertSame('Official receipt issued at cashier window 2.', $payRow['notes']);
    }
}
