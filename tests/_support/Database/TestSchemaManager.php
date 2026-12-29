<?php

namespace Tests\Support\Database;

use CodeIgniter\Database\BaseConnection;
use Config\Database;

/**
 * Provision and reset an isolated PostgreSQL test schema (e.g. `ci4_test`).
 * Never targets or mutates the production `public` schema.
 */
final class TestSchemaManager
{
    private static bool $initialized = false;

    /**
     * All 25 application tables in the isolated test schema.
     *
     * @var list<string>
     */
    private const TABLES = [
        'system_error_resolution_notes',
        'system_error_logs',
        'activities',
        'response_reviews',
        'answers',
        'responses',
        'question_logic',
        'choices',
        'questions',
        'categories',
        'surveys',
        'payments',
        'payment_purposes',
        'news_posts',
        'events',
        'alumni_files',
        'alumni_batch_departments',
        'alumni_batch_colleges',
        'alumni_batches',
        'staffs',
        'user_accounts',
        'alumni',
        'departments',
        'colleges',
        'campuses',
    ];

    public static function getConnection(): BaseConnection
    {
        $db = Database::connect('tests', true);
        self::assertSafeSchema($db);
        $db->simpleQuery('SET search_path TO "' . $db->schema . '"');

        return $db;
    }

    public static function ensureSchema(?BaseConnection $db = null): BaseConnection
    {
        $db ??= self::getConnection();
        self::assertSafeSchema($db);
        $schema = $db->schema;

        if (self::$initialized) {
            $db->simpleQuery('SET search_path TO "' . $schema . '"');
            return $db;
        }

        $forceRebuild = filter_var(getenv('REBUILD_TEST_SCHEMA') ?: false, FILTER_VALIDATE_BOOLEAN);
        $tableCount = 0;
        if (! $forceRebuild) {
            $cntRow = $db->query(
                'SELECT COUNT(*)::int AS cnt FROM information_schema.tables WHERE table_schema = ?',
                [$schema]
            )->getRowArray();
            $tableCount = (int) ($cntRow['cnt'] ?? 0);
        }

        if ($forceRebuild || $tableCount !== count(self::TABLES)) {
            $ddl = self::buildSchemaDdl($schema);
            $result = $db->simpleQuery($ddl);
            if ($result === false) {
                $err = $db->error();
                throw new \RuntimeException(
                    'Failed to provision isolated PostgreSQL test schema "' . $schema . '": ' . ($err['message'] ?? 'Unknown error')
                );
            }
        }

        $db->simpleQuery('SET search_path TO "' . $schema . '"');
        $db->simpleQuery('ALTER TABLE "' . $schema . '".user_accounts ADD COLUMN IF NOT EXISTS must_change_password boolean NOT NULL DEFAULT false');
        $db->simpleQuery('ALTER TABLE "' . $schema . '".activities ADD COLUMN IF NOT EXISTS event_type text NOT NULL DEFAULT \'action\'');
        $db->simpleQuery('ALTER TABLE "' . $schema . '".activities ADD COLUMN IF NOT EXISTS http_method varchar(16)');
        $db->simpleQuery('ALTER TABLE "' . $schema . '".activities ADD COLUMN IF NOT EXISTS route text');
        $db->simpleQuery('ALTER TABLE "' . $schema . '".activities ADD COLUMN IF NOT EXISTS page text');
        $currentSchema = (string) (($db->query('SELECT current_schema() AS s')->getRowArray()['s'] ?? ''));
        if ($currentSchema !== $schema) {
            throw new \RuntimeException(
                'Expected active search_path schema "' . $schema . '", got "' . $currentSchema . '". Aborting to protect public schema.'
            );
        }

        self::$initialized = true;

        return $db;
    }

    public static function resetTables(?BaseConnection $db = null): void
    {
        $db ??= self::ensureSchema();
        self::assertSafeSchema($db);
        $schema = $db->schema;

        $qualified = array_map(
            static fn (string $table): string => '"' . $schema . '"."' . $table . '"',
            self::TABLES
        );

        $ok = $db->simpleQuery(
            'SET search_path TO "' . $schema . '"; TRUNCATE TABLE ' . implode(', ', $qualified) . ' RESTART IDENTITY CASCADE'
        );
        if ($ok === false) {
            $err = $db->error();
            throw new \RuntimeException('Failed to reset test tables: ' . ($err['message'] ?? 'Unknown error'));
        }
    }

    private static function assertSafeSchema(BaseConnection $db): void
    {
        if (strtolower((string) $db->DBDriver) !== 'postgre') {
            throw new \RuntimeException('TestSchemaManager requires Postgre DBDriver, got: ' . $db->DBDriver);
        }

        $schema = strtolower(trim((string) ($db->schema ?? '')));
        if (
            $schema === ''
            || preg_match('/^(ci4_test|test_)[a-z0-9_]{0,50}$/', $schema) !== 1
        ) {
            throw new \RuntimeException('Unsafe PostgreSQL test schema "' . $schema . '". Schema must start with "ci4_test" or "test_".');
        }
    }

    private static function buildSchemaDdl(string $schema): string
    {
        return <<<SQL
DROP SCHEMA IF EXISTS "{$schema}" CASCADE;
CREATE SCHEMA "{$schema}";
SET search_path TO "{$schema}";

CREATE TYPE activity_user_type AS ENUM ('staff', 'alumni', 'admin', 'coordinator', 'developer');
CREATE TYPE alumni_file_type AS ENUM ('profile_picture', 'employment_proof', 'alumni_id_photo');
CREATE TYPE alumni_status AS ENUM ('active', 'pending', 'inactive', 'incomplete');
CREATE TYPE payment_method AS ENUM ('cash', 'gcash', 'maya', 'bank_transfer', 'online_portal', 'over_the_counter');
CREATE TYPE payment_status AS ENUM ('pending', 'verified', 'rejected', 'refunded');
CREATE TYPE payment_type AS ENUM ('alumni_id', 'event_fee', 'membership', 'graduation_fee', 'donation', 'document_cert', 'other');
CREATE TYPE question_logic_action AS ENUM ('next_section', 'go_to_section', 'submit');
CREATE TYPE question_type AS ENUM ('text', 'multiple_choice', 'rating', 'image', 'checkbox');
CREATE TYPE response_review_decision AS ENUM ('pending', 'reviewed', 'approved', 'rejected', 'needs_revision');
CREATE TYPE response_review_status AS ENUM ('pending', 'reviewed', 'approved', 'rejected', 'needs_revision');
CREATE TYPE staff_role AS ENUM ('Developer', 'Head Admin', 'Coordinator', 'Department Staff');
CREATE TYPE staff_status AS ENUM ('Active', 'Inactive');

CREATE TABLE campuses (
    "Campus_ID" integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "School_Name" varchar(255) NOT NULL DEFAULT 'USTP',
    "Abbreviation" varchar(50) NOT NULL DEFAULT 'USTP',
    "Campus" varchar(150) NOT NULL,
    "Address" text NOT NULL DEFAULT '',
    "Alumni_Head_Email" varchar(255) UNIQUE,
    alumni_assoc_name varchar(150),
    id_signatory_name varchar(150),
    id_signatory_title varchar(150),
    "Created_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Updated_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE colleges (
    "College_ID" integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Campus_ID" integer NOT NULL REFERENCES campuses("Campus_ID") ON UPDATE CASCADE ON DELETE CASCADE,
    "College_Name" varchar(255) NOT NULL,
    "Abbreviation" varchar(50) NOT NULL DEFAULT '',
    "Created_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Updated_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE departments (
    "Department_ID" integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Campus_ID" integer NOT NULL REFERENCES campuses("Campus_ID") ON UPDATE CASCADE ON DELETE CASCADE,
    "College_ID" integer NOT NULL REFERENCES colleges("College_ID") ON UPDATE CASCADE ON DELETE CASCADE,
    "Department_Name" varchar(255) NOT NULL,
    "Abbreviation" varchar(50) NOT NULL DEFAULT '',
    "Coordinator_Name" varchar(200),
    "Created_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Updated_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_department UNIQUE ("College_ID", "Department_Name")
);

CREATE TABLE alumni (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    alumni_id varchar(30) UNIQUE,
    "FirstName" varchar(150) NOT NULL,
    "LastName" varchar(150) NOT NULL,
    "Email" varchar(255) UNIQUE,
    "GraduationYear" integer NOT NULL,
    "College_ID" integer REFERENCES colleges("College_ID") ON UPDATE CASCADE,
    "Status" alumni_status DEFAULT 'pending'::alumni_status,
    "Department_ID" integer REFERENCES departments("Department_ID") ON UPDATE CASCADE,
    "Province" varchar(150),
    "Municipality" varchar(150),
    "Barangay" varchar(150),
    "Contact_Number" varchar(30),
    birth_month integer CHECK (birth_month IS NULL OR (birth_month >= 1 AND birth_month <= 12)),
    birth_date integer CHECK (birth_date IS NULL OR (birth_date >= 1 AND birth_date <= 31)),
    birth_year integer CHECK (birth_year IS NULL OR (birth_year >= 1900 AND birth_year <= 2100)),
    emergency_contact varchar(30),
    emergency_contact_name text,
    sex varchar(30),
    suffix varchar(30),
    consent_accepted_at timestamp with time zone,
    consecutive_missed_surveys integer NOT NULL DEFAULT 0,
    last_inactivity_check_at timestamp with time zone,
    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE user_accounts (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "First_Name" varchar(200),
    "Last_Name" varchar(200),
    "Middle_Name" varchar(100),
    "Suffix" varchar(30),
    "Role" varchar(200) DEFAULT 'Head_Admin',
    "Email" varchar(200),
    "College" varchar(200),
    "Department" varchar(200),
    "Campus" integer,
    account_id varchar(30) UNIQUE REFERENCES alumni(alumni_id) ON UPDATE CASCADE ON DELETE SET NULL,
    "Password" varchar(255),
    status varchar(20) NOT NULL DEFAULT 'Active',
    must_change_password boolean NOT NULL DEFAULT false,
    created_at timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE staffs (
    "Staff_ID" integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Campus_ID" integer NOT NULL REFERENCES campuses("Campus_ID") ON UPDATE CASCADE,
    "College_ID" integer REFERENCES colleges("College_ID") ON UPDATE CASCADE ON DELETE SET NULL,
    "Department_ID" integer REFERENCES departments("Department_ID") ON UPDATE CASCADE ON DELETE SET NULL,
    "First_Name" varchar(100) NOT NULL,
    "Middle_Name" varchar(100),
    "Last_Name" varchar(100) NOT NULL,
    "Suffix" varchar(30),
    "Email" varchar(255) NOT NULL UNIQUE,
    "Contact_Number" varchar(20),
    "Position" varchar(100) NOT NULL DEFAULT 'Coordinator',
    "Role" staff_role NOT NULL DEFAULT 'Coordinator'::staff_role,
    "Status" staff_status DEFAULT 'Active'::staff_status,
    "Created_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Updated_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE alumni_batches (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "GraduationYear" integer NOT NULL,
    "Campus_ID" bigint,
    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE alumni_batch_colleges (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Campus_ID" bigint NOT NULL,
    "GraduationYear" integer NOT NULL,
    "College_ID" bigint NOT NULL,
    created_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT unique_batch_campus_college UNIQUE ("Campus_ID", "GraduationYear", "College_ID")
);

CREATE TABLE alumni_batch_departments (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "GraduationYear" integer NOT NULL,
    "College_ID" bigint NOT NULL,
    "Department_ID" bigint NOT NULL,
    created_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT unique_batch_department UNIQUE ("GraduationYear", "Department_ID")
);

CREATE TABLE alumni_files (
    "File_ID" integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Alumni_ID" integer NOT NULL REFERENCES alumni(id) ON UPDATE CASCADE ON DELETE CASCADE,
    "File_Type" alumni_file_type NOT NULL,
    "Original_Name" varchar(255),
    "Stored_Name" varchar(255) NOT NULL,
    "File_Path" varchar(500) NOT NULL,
    "Mime_Type" varchar(100),
    "File_Size" integer,
    "Uploaded_At" timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE events (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Name" varchar(255),
    "Date" date,
    time time without time zone,
    time_end time without time zone,
    "Location" varchar(255),
    "Status" varchar(50),
    short_description text,
    posted_by integer REFERENCES user_accounts(id) ON DELETE SET NULL,
    posted_by_name varchar(200),
    posted_by_role varchar(100),
    campus_id integer REFERENCES campuses("Campus_ID") ON DELETE SET NULL,
    college_id integer REFERENCES colleges("College_ID") ON DELETE SET NULL,
    department_id integer REFERENCES departments("Department_ID") ON DELETE SET NULL,
    created_at timestamp with time zone DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE news_posts (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    title varchar(255) NOT NULL,
    content text NOT NULL,
    link_url varchar(500),
    image_path varchar(500),
    image_paths text,
    author_name varchar(200) NOT NULL DEFAULT 'Admin',
    author_role varchar(100),
    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE payment_purposes (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    code varchar(50) NOT NULL UNIQUE,
    name varchar(150) NOT NULL,
    description varchar(255),
    default_amount numeric(10, 2),
    is_active boolean NOT NULL DEFAULT true,
    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE payments (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    transaction_ref varchar(100) NOT NULL UNIQUE,
    alumni_id integer,
    student_number varchar(50),
    payer_name varchar(255) NOT NULL,
    payer_email varchar(255),
    payer_contact varchar(50),
    campus_id integer,
    college_id integer,
    payment_type payment_type NOT NULL DEFAULT 'other'::payment_type,
    payment_purpose_id integer NOT NULL REFERENCES payment_purposes(id),
    description varchar(255),
    amount numeric(10, 2) NOT NULL CHECK (amount >= 0),
    payment_method payment_method NOT NULL DEFAULT 'cash'::payment_method,
    channel_reference varchar(150),
    status payment_status NOT NULL DEFAULT 'pending'::payment_status,
    proof_file varchar(500),
    submitted_by_role varchar(100),
    coordinator_id integer,
    notes text,
    verified_by integer,
    verified_at timestamp without time zone,
    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE surveys (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    title varchar(255) NOT NULL,
    description text,
    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status varchar(50) DEFAULT 'open',
    allow_multiple_responses boolean NOT NULL DEFAULT false,
    current_batch integer DEFAULT 1,
    open_datetime timestamp without time zone,
    close_datetime timestamp without time zone,
    survey_state varchar(50) DEFAULT 'not posted',
    "Campus_ID" integer REFERENCES campuses("Campus_ID") ON UPDATE CASCADE ON DELETE RESTRICT,
    "College_ID" integer REFERENCES colleges("College_ID") ON UPDATE CASCADE ON DELETE RESTRICT,
    "Department_ID" integer REFERENCES departments("Department_ID") ON UPDATE CASCADE ON DELETE RESTRICT,
    campus_id bigint REFERENCES campuses("Campus_ID") ON UPDATE CASCADE ON DELETE SET NULL,
    scheduled_for timestamp with time zone,
    inactivity_processed_at timestamp with time zone
);

CREATE TABLE categories (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    survey_id integer NOT NULL REFERENCES surveys(id) ON DELETE CASCADE,
    category_name varchar(255) NOT NULL,
    description text,
    order_number integer DEFAULT 1
);

CREATE TABLE questions (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    question_text text NOT NULL,
    question_type question_type NOT NULL DEFAULT 'text'::question_type,
    analytics_key varchar(100),
    category_id integer NOT NULL REFERENCES categories(id) ON DELETE CASCADE,
    required boolean NOT NULL DEFAULT true,
    question_order integer NOT NULL DEFAULT 0,
    rating_min smallint CHECK (rating_min IS NULL OR (rating_min >= 0 AND rating_min <= 255)),
    rating_max smallint CHECK (rating_max IS NULL OR (rating_max >= 0 AND rating_max <= 255)),
    rating_min_label varchar(100),
    rating_max_label varchar(100)
);

CREATE TABLE choices (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    question_id integer NOT NULL REFERENCES questions(id) ON DELETE CASCADE,
    choice_text varchar(255) NOT NULL
);

CREATE TABLE question_logic (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    question_id integer NOT NULL REFERENCES questions(id) ON DELETE CASCADE,
    choice_id integer NOT NULL REFERENCES choices(id) ON DELETE CASCADE,
    action question_logic_action NOT NULL,
    target_category_id integer REFERENCES categories(id) ON DELETE SET NULL
);

CREATE TABLE responses (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    survey_id integer NOT NULL REFERENCES surveys(id) ON DELETE CASCADE,
    user_email varchar(255),
    submitted_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    survey_number integer DEFAULT 1,
    user_name varchar(255),
    user_id varchar(30) REFERENCES user_accounts(account_id) ON UPDATE CASCADE ON DELETE SET NULL,
    review_status response_review_status NOT NULL DEFAULT 'pending'::response_review_status,
    CONSTRAINT unique_response_per_batch UNIQUE (survey_id, survey_number, user_email)
);

CREATE TABLE answers (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    response_id integer NOT NULL REFERENCES responses(id) ON DELETE CASCADE,
    question_id integer NOT NULL REFERENCES questions(id) ON DELETE CASCADE,
    choice_id integer REFERENCES choices(id) ON DELETE SET NULL,
    answer_text text,
    answer_image_path varchar(500)
);

CREATE TABLE response_reviews (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    response_id integer NOT NULL REFERENCES responses(id) ON DELETE CASCADE,
    reviewer_id integer NOT NULL REFERENCES staffs("Staff_ID"),
    review_status response_review_decision NOT NULL,
    review_comment text,
    reviewed_at timestamp without time zone DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE activities (
    id integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    user_id integer NOT NULL DEFAULT 0,
    user_type text,
    action varchar(255) NOT NULL,
    category varchar(100) NOT NULL DEFAULT 'general',
    description text,
    details jsonb,
    ip_address varchar(64),
    user_agent text,
    created_date date DEFAULT CURRENT_DATE,
    created_time time without time zone DEFAULT CURRENT_TIME,
    created_at timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_name text,
    user_role text,
    campus_id bigint,
    college_id bigint,
    department_id bigint,
    module text,
    affected_record_id text,
    status text NOT NULL DEFAULT 'success',
    correlation_id text,
    event_type text NOT NULL DEFAULT 'action',
    http_method varchar(16),
    route text,
    page text
);

CREATE TABLE system_error_logs (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    fingerprint text NOT NULL,
    error_type text NOT NULL,
    severity text NOT NULL CHECK (severity = ANY (ARRAY['critical'::text, 'high'::text, 'medium'::text, 'low'::text])),
    error_message text NOT NULL,
    module text NOT NULL DEFAULT 'general',
    endpoint text,
    http_status integer,
    user_id bigint,
    user_name text,
    user_role text,
    campus_id bigint,
    correlation_id text,
    technical_details jsonb,
    stack_trace text,
    resolution_status text NOT NULL DEFAULT 'unresolved' CHECK (resolution_status = ANY (ARRAY['unresolved'::text, 'investigating'::text, 'resolved'::text])),
    created_at timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE system_error_resolution_notes (
    id bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    error_id bigint NOT NULL REFERENCES system_error_logs(id) ON DELETE CASCADE,
    fingerprint text,
    previous_status text,
    new_status text NOT NULL,
    note text,
    updated_by_user_id bigint,
    updated_by_name text,
    created_at timestamp with time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX idx_payments_method_channel_ref_unique
    ON payments (payment_method, LOWER(TRIM(channel_reference)))
    WHERE channel_reference IS NOT NULL AND TRIM(channel_reference) <> '';
SQL;
    }
}
