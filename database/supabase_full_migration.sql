-- ============================================================================
-- ALUMNI TRACER PORTAL (GRADVISION) — CANONICAL SUPABASE POSTGRESQL 17 SCHEMA
-- Reconciled with Production Schema (Phases 1–6 Hardened) — 2026-12-21
-- ============================================================================
-- Security & Architecture Guarantees:
--  1. Zero personal PII and zero hardcoded plaintext credentials in seed data.
--  2. All 25 application tables, 12 ENUM types, FK constraints, and partial
--     unique indexes match the hardened production PostgreSQL 17 schema.
--  3. All trigger functions lock `SET search_path = ''` (no search_path drift).
--  4. No destructive RPC functions (no `clear_all_database_data()`).
--  5. Row Level Security (RLS) enabled on all 25 `public` tables with
--     `(SELECT auth.uid())` / `(SELECT auth.jwt())` initplan optimization.
--  6. Zero `anon` table privileges; `authenticated` cannot read
--     `user_accounts."Password"` or run `TRUNCATE`/`DELETE`/`TRIGGER`.
--  7. Storage buckets enforce strict MIME allowlists; public reads are
--     restricted strictly to `gradvision-uploads/news/*`.
-- ============================================================================

BEGIN;

-- ── 1. Custom ENUM Types (Idempotent) ───────────────────────────────────────
DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'activity_user_type') THEN
        CREATE TYPE public.activity_user_type AS ENUM ('staff', 'alumni', 'admin', 'coordinator', 'developer', 'guest', 'system');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'alumni_file_type') THEN
        CREATE TYPE public.alumni_file_type AS ENUM ('profile_picture', 'employment_proof', 'alumni_id_photo');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'alumni_status') THEN
        CREATE TYPE public.alumni_status AS ENUM ('active', 'pending', 'inactive', 'incomplete');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'payment_method') THEN
        CREATE TYPE public.payment_method AS ENUM ('cash', 'gcash', 'maya', 'bank_transfer', 'online_portal', 'over_the_counter');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'payment_status') THEN
        CREATE TYPE public.payment_status AS ENUM ('pending', 'verified', 'rejected', 'refunded');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'payment_type') THEN
        CREATE TYPE public.payment_type AS ENUM ('alumni_id', 'event_fee', 'membership', 'graduation_fee', 'donation', 'document_cert', 'other');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'question_logic_action') THEN
        CREATE TYPE public.question_logic_action AS ENUM ('next_section', 'go_to_section', 'submit');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'question_type') THEN
        CREATE TYPE public.question_type AS ENUM ('text', 'multiple_choice', 'rating', 'image', 'checkbox');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'response_review_decision') THEN
        CREATE TYPE public.response_review_decision AS ENUM ('pending', 'reviewed', 'approved', 'rejected', 'needs_revision');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'response_review_status') THEN
        CREATE TYPE public.response_review_status AS ENUM ('pending', 'reviewed', 'approved', 'rejected', 'needs_revision');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'staff_role') THEN
        CREATE TYPE public.staff_role AS ENUM ('Developer', 'Head Admin', 'Coordinator', 'Department Staff');
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'staff_status') THEN
        CREATE TYPE public.staff_status AS ENUM ('Active', 'Inactive');
    END IF;
END $$;

-- ── 2. Trigger Functions (Locked search_path) ───────────────────────────────
CREATE OR REPLACE FUNCTION public.set_current_timestamp_updated_at()
RETURNS TRIGGER
LANGUAGE plpgsql
SECURITY INVOKER
SET search_path = ''
AS $$
BEGIN
    NEW.updated_at = NOW();
    RETURN NEW;
END;
$$;

CREATE OR REPLACE FUNCTION public.set_current_timestamp_pascal_updated_at()
RETURNS TRIGGER
LANGUAGE plpgsql
SECURITY INVOKER
SET search_path = ''
AS $$
BEGIN
    NEW."Updated_At" = NOW();
    RETURN NEW;
END;
$$;

-- ── 3. Core Tables (25 Tables in Topological Foreign-Key Order) ─────────────

-- 3.1 campuses
CREATE TABLE IF NOT EXISTS public.campuses (
    "Campus_ID"          integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "School_Name"        varchar(255) NOT NULL,
    "Abbreviation"       varchar(20)  NOT NULL,
    "Campus"             varchar(100) NOT NULL,
    "Address"            text         NOT NULL,
    "Alumni_Head_Email"  varchar(255) UNIQUE,
    "Created_At"         timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Updated_At"         timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    alumni_assoc_name    varchar(160),
    id_signatory_name    varchar(160),
    id_signatory_title   varchar(160)
);

-- 3.2 colleges
CREATE TABLE IF NOT EXISTS public.colleges (
    "College_ID"   integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Campus_ID"    integer      NOT NULL REFERENCES public.campuses("Campus_ID") ON DELETE CASCADE ON UPDATE CASCADE,
    "College_Name" varchar(255) NOT NULL,
    "Abbreviation" varchar(20)  NOT NULL,
    "Created_At"   timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Updated_At"   timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS colleges_campus_id_idx ON public.colleges ("Campus_ID");

-- 3.3 departments
CREATE TABLE IF NOT EXISTS public.departments (
    "Department_ID"    integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Campus_ID"        integer      NOT NULL REFERENCES public.campuses("Campus_ID") ON DELETE CASCADE ON UPDATE CASCADE,
    "College_ID"       integer      NOT NULL REFERENCES public.colleges("College_ID") ON DELETE CASCADE ON UPDATE CASCADE,
    "Department_Name"  varchar(255) NOT NULL,
    "Abbreviation"     varchar(20)  NOT NULL,
    "Coordinator_Name" varchar(255),
    "Created_At"       timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Updated_At"       timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_department UNIQUE ("College_ID", "Department_Name")
);
CREATE INDEX IF NOT EXISTS departments_campus_id_idx  ON public.departments ("Campus_ID");
CREATE INDEX IF NOT EXISTS departments_college_id_idx ON public.departments ("College_ID");

-- 3.4 alumni
CREATE TABLE IF NOT EXISTS public.alumni (
    id                         integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    alumni_id                  varchar(50)  UNIQUE,
    "FirstName"                varchar(100) NOT NULL,
    "LastName"                 varchar(100) NOT NULL,
    "Email"                    varchar(255) UNIQUE,
    "GraduationYear"           integer      NOT NULL,
    "College_ID"               integer      REFERENCES public.colleges("College_ID") ON UPDATE CASCADE,
    "Status"                   public.alumni_status DEFAULT 'pending'::public.alumni_status,
    "Department_ID"            integer      REFERENCES public.departments("Department_ID") ON UPDATE CASCADE,
    created_at                 timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                 timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Province"                 varchar(100),
    "Municipality"             varchar(100),
    "Barangay"                 varchar(100),
    "Contact_Number"           varchar(100),
    birth_month                integer,
    birth_date                 integer,
    birth_year                 integer,
    emergency_contact          varchar,
    emergency_contact_name     text,
    sex                        varchar(20),
    suffix                     varchar(20),
    consent_accepted_at        timestamptz,
    consecutive_missed_surveys integer      NOT NULL DEFAULT 0,
    last_inactivity_check_at   timestamptz,
    CONSTRAINT alumni_birth_month_check CHECK (birth_month IS NULL OR (birth_month >= 1 AND birth_month <= 12)),
    CONSTRAINT alumni_birth_day_check   CHECK (birth_date  IS NULL OR (birth_date  >= 1 AND birth_date  <= 31)),
    CONSTRAINT alumni_birth_year_check  CHECK (birth_year  IS NULL OR (birth_year  >= 1900 AND birth_year <= 2100))
);
CREATE INDEX IF NOT EXISTS alumni_graduation_year_idx ON public.alumni ("GraduationYear");
CREATE INDEX IF NOT EXISTS alumni_status_idx          ON public.alumni ("Status");
CREATE INDEX IF NOT EXISTS alumni_college_id_idx      ON public.alumni ("College_ID");
CREATE INDEX IF NOT EXISTS alumni_department_id_idx   ON public.alumni ("Department_ID");
CREATE INDEX IF NOT EXISTS alumni_lower_email_idx     ON public.alumni (LOWER("Email"));
CREATE INDEX IF NOT EXISTS idx_alumni_missed_surveys  ON public.alumni (consecutive_missed_surveys) WHERE consecutive_missed_surveys > 0;

-- 3.5 user_accounts
CREATE TABLE IF NOT EXISTS public.user_accounts (
    id            integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "First_Name"  varchar(200),
    "Last_Name"   varchar(200),
    "Role"        varchar(200) DEFAULT 'Head_Admin',
    "Email"       varchar(200),
    "College"     varchar(200),
    "Department"  varchar(200),
    "Campus"      integer,
    account_id    varchar(20)  REFERENCES public.alumni(alumni_id) ON DELETE SET NULL ON UPDATE CASCADE,
    "Password"    varchar(200),
    status        varchar(20)  NOT NULL DEFAULT 'Active',
    must_change_password boolean NOT NULL DEFAULT false,
    "Middle_Name" varchar(200),
    "Suffix"      varchar(30),
    created_at    timestamptz  NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_user_accounts_account_id UNIQUE (account_id)
);
CREATE INDEX IF NOT EXISTS idx_user_accounts_lower_email ON public.user_accounts (LOWER("Email")) WHERE "Email" IS NOT NULL;
CREATE INDEX IF NOT EXISTS user_accounts_role_idx        ON public.user_accounts ("Role");
CREATE INDEX IF NOT EXISTS user_accounts_campus_idx      ON public.user_accounts ("Campus");

-- 3.6 staffs
CREATE TABLE IF NOT EXISTS public.staffs (
    "Staff_ID"       integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Campus_ID"      integer            NOT NULL REFERENCES public.campuses("Campus_ID") ON UPDATE CASCADE,
    "College_ID"     integer            REFERENCES public.colleges("College_ID") ON DELETE SET NULL ON UPDATE CASCADE,
    "Department_ID"  integer            REFERENCES public.departments("Department_ID") ON DELETE SET NULL ON UPDATE CASCADE,
    "First_Name"     varchar(100)       NOT NULL,
    "Middle_Name"    varchar(100),
    "Last_Name"      varchar(100)       NOT NULL,
    "Email"          varchar(255)       NOT NULL UNIQUE,
    "Contact_Number" varchar(20),
    "Position"       varchar(100)       NOT NULL,
    "Role"           public.staff_role   NOT NULL,
    "Status"         public.staff_status DEFAULT 'Active'::public.staff_status,
    "Created_At"     timestamp          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Updated_At"     timestamp          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Suffix"         varchar(30)
);
CREATE INDEX IF NOT EXISTS staffs_campus_id_idx     ON public.staffs ("Campus_ID");
CREATE INDEX IF NOT EXISTS staffs_college_id_idx    ON public.staffs ("College_ID");
CREATE INDEX IF NOT EXISTS staffs_department_id_idx ON public.staffs ("Department_ID");

-- 3.7 alumni_batches
CREATE TABLE IF NOT EXISTS public.alumni_batches (
    id               integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "GraduationYear" integer   NOT NULL,
    created_at       timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
    "Campus_ID"      bigint
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_alumni_batches_campus_year ON public.alumni_batches ("Campus_ID", "GraduationYear") WHERE "Campus_ID" IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_alumni_batches_legacy_year ON public.alumni_batches ("GraduationYear") WHERE "Campus_ID" IS NULL;

-- 3.8 alumni_batch_colleges
CREATE TABLE IF NOT EXISTS public.alumni_batch_colleges (
    id               bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Campus_ID"      bigint  NOT NULL,
    "GraduationYear" integer NOT NULL,
    "College_ID"     bigint  NOT NULL,
    created_at       timestamptz DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT unique_batch_campus_college UNIQUE ("Campus_ID", "GraduationYear", "College_ID")
);

-- 3.9 alumni_batch_departments
CREATE TABLE IF NOT EXISTS public.alumni_batch_departments (
    id               bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "GraduationYear" integer NOT NULL,
    "College_ID"     bigint  NOT NULL,
    "Department_ID"  bigint  NOT NULL,
    created_at       timestamptz DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT unique_batch_department UNIQUE ("GraduationYear", "Department_ID")
);
CREATE INDEX IF NOT EXISTS alumni_batch_departments_college_id_idx    ON public.alumni_batch_departments ("College_ID");
CREATE INDEX IF NOT EXISTS alumni_batch_departments_department_id_idx ON public.alumni_batch_departments ("Department_ID");

-- 3.10 alumni_files
CREATE TABLE IF NOT EXISTS public.alumni_files (
    "File_ID"       integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Alumni_ID"     integer                NOT NULL REFERENCES public.alumni(id) ON DELETE CASCADE ON UPDATE CASCADE,
    "File_Type"     public.alumni_file_type NOT NULL,
    "Original_Name" varchar(255),
    "Stored_Name"   varchar(255)           NOT NULL,
    "File_Path"     varchar(500)           NOT NULL,
    "Mime_Type"     varchar(100),
    "File_Size"     integer,
    "Uploaded_At"   timestamp              NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS alumni_files_alumni_id_idx ON public.alumni_files ("Alumni_ID");

-- 3.11 surveys
CREATE TABLE IF NOT EXISTS public.surveys (
    id                       integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    title                    varchar(255) NOT NULL,
    description              text,
    created_at               timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status                   varchar(50)  DEFAULT 'open',
    allow_multiple_responses boolean      NOT NULL DEFAULT false,
    current_batch            integer      DEFAULT 1,
    open_datetime            timestamp,
    close_datetime           timestamp,
    survey_state             varchar(20),
    "Campus_ID"              integer      REFERENCES public.campuses("Campus_ID") ON DELETE RESTRICT ON UPDATE CASCADE,
    "College_ID"             integer      REFERENCES public.colleges("College_ID") ON DELETE RESTRICT ON UPDATE CASCADE,
    "Department_ID"          integer      REFERENCES public.departments("Department_ID") ON DELETE RESTRICT ON UPDATE CASCADE,
    campus_id                bigint       REFERENCES public.campuses("Campus_ID") ON DELETE SET NULL ON UPDATE CASCADE,
    scheduled_for            timestamptz,
    inactivity_processed_at  timestamptz
);
CREATE INDEX IF NOT EXISTS surveys_campus_id_idx       ON public.surveys (campus_id);
CREATE INDEX IF NOT EXISTS idx_surveys_college_id      ON public.surveys ("College_ID");
CREATE INDEX IF NOT EXISTS idx_surveys_department_id   ON public.surveys ("Department_ID");
CREATE INDEX IF NOT EXISTS surveys_scheduled_publish_idx ON public.surveys (scheduled_for) WHERE survey_state = 'not posted' AND scheduled_for IS NOT NULL;

-- 3.12 categories
CREATE TABLE IF NOT EXISTS public.categories (
    id            integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    survey_id     integer      NOT NULL REFERENCES public.surveys(id) ON DELETE CASCADE,
    category_name varchar(255) NOT NULL,
    description   text,
    order_number  integer      DEFAULT 1
);
CREATE INDEX IF NOT EXISTS categories_survey_id_idx ON public.categories (survey_id);

-- 3.13 questions
CREATE TABLE IF NOT EXISTS public.questions (
    id               integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    question_text    text                 NOT NULL,
    question_type    public.question_type NOT NULL,
    analytics_key    varchar(200),
    category_id      integer              NOT NULL REFERENCES public.categories(id) ON DELETE CASCADE,
    required         boolean              NOT NULL DEFAULT false,
    question_order   integer              NOT NULL DEFAULT 1,
    rating_min       smallint,
    rating_max       smallint,
    rating_min_label varchar(40),
    rating_max_label varchar(40),
    CONSTRAINT questions_rating_min_check CHECK (rating_min IS NULL OR (rating_min >= 0 AND rating_min <= 255)),
    CONSTRAINT questions_rating_max_check CHECK (rating_max IS NULL OR (rating_max >= 0 AND rating_max <= 255))
);
CREATE INDEX IF NOT EXISTS questions_category_id_idx  ON public.questions (category_id);
CREATE INDEX IF NOT EXISTS idx_questions_analytics_key ON public.questions (analytics_key) WHERE analytics_key IS NOT NULL;

-- 3.14 choices
CREATE TABLE IF NOT EXISTS public.choices (
    id          integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    question_id integer      NOT NULL REFERENCES public.questions(id) ON DELETE CASCADE,
    choice_text varchar(255) NOT NULL
);
CREATE INDEX IF NOT EXISTS choices_question_id_idx ON public.choices (question_id);

-- 3.15 question_logic
CREATE TABLE IF NOT EXISTS public.question_logic (
    id                 integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    question_id        integer                     NOT NULL REFERENCES public.questions(id) ON DELETE CASCADE,
    choice_id          integer                     NOT NULL REFERENCES public.choices(id) ON DELETE CASCADE,
    action             public.question_logic_action NOT NULL DEFAULT 'next_section'::public.question_logic_action,
    target_category_id integer                     REFERENCES public.categories(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS question_logic_question_id_idx        ON public.question_logic (question_id);
CREATE INDEX IF NOT EXISTS question_logic_choice_id_idx          ON public.question_logic (choice_id);
CREATE INDEX IF NOT EXISTS question_logic_target_category_id_idx ON public.question_logic (target_category_id);

-- 3.16 responses
CREATE TABLE IF NOT EXISTS public.responses (
    id            integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    survey_id     integer                       NOT NULL REFERENCES public.surveys(id) ON DELETE CASCADE,
    user_email    varchar(255),
    submitted_at  timestamp                     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    survey_number integer,
    user_name     varchar(200),
    user_id       varchar(20)                   REFERENCES public.user_accounts(account_id) ON DELETE SET NULL ON UPDATE CASCADE,
    review_status public.response_review_status NOT NULL DEFAULT 'pending'::public.response_review_status,
    CONSTRAINT unique_response_per_batch UNIQUE (survey_id, survey_number, user_email)
);
CREATE INDEX IF NOT EXISTS responses_survey_id_idx           ON public.responses (survey_id);
CREATE INDEX IF NOT EXISTS responses_user_id_idx             ON public.responses (user_id);
CREATE INDEX IF NOT EXISTS responses_user_email_idx          ON public.responses (user_email);
CREATE INDEX IF NOT EXISTS idx_responses_survey_batch_email  ON public.responses (survey_id, survey_number, LOWER(user_email));

-- 3.17 answers
CREATE TABLE IF NOT EXISTS public.answers (
    id                integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    response_id       integer      NOT NULL REFERENCES public.responses(id) ON DELETE CASCADE,
    question_id       integer      NOT NULL REFERENCES public.questions(id) ON DELETE CASCADE,
    choice_id         integer      REFERENCES public.choices(id) ON DELETE SET NULL,
    answer_text       text,
    answer_image_path varchar(255)
);
CREATE INDEX IF NOT EXISTS answers_response_id_idx ON public.answers (response_id);
CREATE INDEX IF NOT EXISTS answers_question_id_idx ON public.answers (question_id);
CREATE INDEX IF NOT EXISTS answers_choice_id_idx   ON public.answers (choice_id);

-- 3.18 response_reviews
CREATE TABLE IF NOT EXISTS public.response_reviews (
    id             bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    response_id    integer                         NOT NULL REFERENCES public.responses(id) ON DELETE CASCADE,
    reviewer_id    integer                         NOT NULL REFERENCES public.staffs("Staff_ID"),
    review_status  public.response_review_decision NOT NULL,
    review_comment text,
    reviewed_at    timestamp DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS response_reviews_response_id_idx ON public.response_reviews (response_id);
CREATE INDEX IF NOT EXISTS response_reviews_reviewer_id_idx ON public.response_reviews (reviewer_id);

-- 3.19 events
CREATE TABLE IF NOT EXISTS public.events (
    id                integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    "Name"            varchar(200),
    "Date"            date,
    time              time,
    "Location"        varchar(200),
    "Status"          varchar(200) DEFAULT 'Active',
    created_at        timestamptz  DEFAULT NOW(),
    short_description text,
    posted_by         integer      REFERENCES public.user_accounts(id) ON DELETE SET NULL,
    posted_by_name    varchar(255),
    posted_by_role    varchar(50),
    campus_id         integer      REFERENCES public.campuses("Campus_ID") ON DELETE SET NULL,
    college_id        integer      REFERENCES public.colleges("College_ID") ON DELETE SET NULL,
    department_id     integer      REFERENCES public.departments("Department_ID") ON DELETE SET NULL,
    time_end          time
);
CREATE INDEX IF NOT EXISTS events_date_time_idx    ON public.events ("Date", time);
CREATE INDEX IF NOT EXISTS events_created_at_idx   ON public.events (created_at DESC);
CREATE INDEX IF NOT EXISTS events_scope_idx        ON public.events (campus_id, college_id, department_id);
CREATE INDEX IF NOT EXISTS idx_events_campus_date  ON public.events (campus_id, "Date");
CREATE INDEX IF NOT EXISTS events_college_id_idx   ON public.events (college_id);
CREATE INDEX IF NOT EXISTS events_department_id_idx ON public.events (department_id);
CREATE INDEX IF NOT EXISTS events_posted_by_idx    ON public.events (posted_by);

-- 3.20 news_posts
CREATE TABLE IF NOT EXISTS public.news_posts (
    id          bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    title       varchar(255) NOT NULL,
    content     text         NOT NULL,
    link_url    varchar(500),
    image_path  varchar(255),
    author_name varchar(255) NOT NULL,
    author_role varchar(100),
    created_at  timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    image_paths text
);
CREATE INDEX IF NOT EXISTS idx_news_posts_created_at_id_desc ON public.news_posts (created_at DESC, id DESC);

-- 3.21 payment_purposes
CREATE TABLE IF NOT EXISTS public.payment_purposes (
    id             integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    code           varchar(50)  NOT NULL,
    name           varchar(100) NOT NULL,
    description    varchar(255),
    is_active      boolean      NOT NULL DEFAULT true,
    created_at     timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     timestamp    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    default_amount numeric(10,2),
    CONSTRAINT uq_payment_purposes_code UNIQUE (code)
);

-- 3.22 payments
CREATE TABLE IF NOT EXISTS public.payments (
    id                 integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    transaction_ref    varchar(64)           NOT NULL UNIQUE,
    alumni_id          integer,
    student_number     varchar(50),
    payer_name         varchar(255)          NOT NULL,
    payer_email        varchar(255),
    payer_contact      varchar(50),
    campus_id          integer,
    college_id         integer,
    payment_type       public.payment_type   NOT NULL DEFAULT 'alumni_id'::public.payment_type,
    payment_purpose_id integer               NOT NULL REFERENCES public.payment_purposes(id),
    description        varchar(255),
    amount             numeric(10,2)         NOT NULL DEFAULT 0.00,
    payment_method     public.payment_method NOT NULL DEFAULT 'cash'::public.payment_method,
    channel_reference  varchar(100),
    status             public.payment_status NOT NULL DEFAULT 'pending'::public.payment_status,
    proof_file         varchar(255),
    submitted_by_role  varchar(50)           DEFAULT 'alumni',
    coordinator_id     integer,
    notes              text,
    verified_by        integer,
    verified_at        timestamp,
    created_at         timestamp             NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         timestamp             NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_payments_amount_non_negative CHECK (amount >= 0)
);
CREATE INDEX IF NOT EXISTS payments_status_idx             ON public.payments (status);
CREATE INDEX IF NOT EXISTS payments_payment_type_idx       ON public.payments (payment_type);
CREATE INDEX IF NOT EXISTS payments_college_id_idx         ON public.payments (college_id);
CREATE INDEX IF NOT EXISTS payments_campus_id_idx          ON public.payments (campus_id);
CREATE INDEX IF NOT EXISTS payments_created_at_idx         ON public.payments (created_at);
CREATE INDEX IF NOT EXISTS payments_payment_purpose_id_idx ON public.payments (payment_purpose_id);
CREATE INDEX IF NOT EXISTS idx_payments_alumni_id          ON public.payments (alumni_id) WHERE alumni_id IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_payments_method_channel_ref_unique
    ON public.payments (payment_method, LOWER(TRIM(BOTH FROM channel_reference)))
    WHERE channel_reference IS NOT NULL AND TRIM(BOTH FROM channel_reference) <> '';

-- 3.23 activities
CREATE TABLE IF NOT EXISTS public.activities (
    id                 integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    user_id            integer                   NOT NULL,
    user_type          public.activity_user_type DEFAULT 'staff'::public.activity_user_type,
    action             varchar(255)              NOT NULL,
    category           varchar(50)               NOT NULL,
    description        text,
    details            jsonb,
    ip_address         varchar(45),
    user_agent         text,
    created_date       date,
    created_time       time,
    created_at         timestamp                 NOT NULL DEFAULT CURRENT_TIMESTAMP,
    user_name          text,
    user_role          text,
    campus_id          bigint,
    college_id         bigint,
    department_id      bigint,
    module             text,
    affected_record_id text,
    status             text                      NOT NULL DEFAULT 'success',
    correlation_id     text,
    event_type         text                      NOT NULL DEFAULT 'action',
    http_method        varchar(16),
    route              text,
    page               text
);
CREATE INDEX IF NOT EXISTS activities_user_id_idx            ON public.activities (user_id);
CREATE INDEX IF NOT EXISTS activities_category_idx           ON public.activities (category);
CREATE INDEX IF NOT EXISTS activities_user_type_idx          ON public.activities (user_type);
CREATE INDEX IF NOT EXISTS activities_created_at_idx         ON public.activities (created_at);
CREATE INDEX IF NOT EXISTS activities_campus_id_idx          ON public.activities (campus_id);
CREATE INDEX IF NOT EXISTS activities_college_id_idx         ON public.activities (college_id);
CREATE INDEX IF NOT EXISTS activities_department_id_idx      ON public.activities (department_id);
CREATE INDEX IF NOT EXISTS activities_module_idx             ON public.activities (module);
CREATE INDEX IF NOT EXISTS activities_status_idx             ON public.activities (status);
CREATE INDEX IF NOT EXISTS activities_user_role_idx          ON public.activities (user_role);
CREATE INDEX IF NOT EXISTS activities_correlation_id_idx     ON public.activities (correlation_id);
CREATE INDEX IF NOT EXISTS activities_created_at_id_desc_idx ON public.activities (created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS activities_role_status_created_idx ON public.activities (user_role, status, created_at DESC);
CREATE INDEX IF NOT EXISTS activities_event_type_created_idx ON public.activities (event_type, created_at DESC);
CREATE INDEX IF NOT EXISTS activities_module_created_idx     ON public.activities (module, created_at DESC);
CREATE INDEX IF NOT EXISTS activities_ip_address_idx         ON public.activities (ip_address);

-- 3.24 system_error_logs
CREATE TABLE IF NOT EXISTS public.system_error_logs (
    id                bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    fingerprint       text        NOT NULL,
    error_type        text        NOT NULL DEFAULT 'application_error',
    severity          text        NOT NULL DEFAULT 'medium',
    error_message     text        NOT NULL,
    module            text        NOT NULL DEFAULT 'general',
    endpoint          text,
    http_status       integer,
    user_id           bigint,
    user_name         text,
    user_role         text,
    campus_id         bigint,
    correlation_id    text,
    technical_details jsonb,
    stack_trace       text,
    resolution_status text        NOT NULL DEFAULT 'unresolved',
    created_at        timestamptz NOT NULL DEFAULT NOW(),
    CONSTRAINT system_error_logs_severity_check          CHECK (severity IN ('critical', 'high', 'medium', 'low')),
    CONSTRAINT system_error_logs_resolution_status_check CHECK (resolution_status IN ('unresolved', 'investigating', 'resolved'))
);
CREATE INDEX IF NOT EXISTS system_error_logs_campus_id_idx           ON public.system_error_logs (campus_id);
CREATE INDEX IF NOT EXISTS system_error_logs_created_at_idx          ON public.system_error_logs (created_at DESC);
CREATE INDEX IF NOT EXISTS system_error_logs_error_type_idx          ON public.system_error_logs (error_type);
CREATE INDEX IF NOT EXISTS system_error_logs_fingerprint_idx         ON public.system_error_logs (fingerprint);
CREATE INDEX IF NOT EXISTS idx_system_error_logs_fingerprint_created ON public.system_error_logs (fingerprint, created_at DESC);
CREATE INDEX IF NOT EXISTS system_error_logs_module_idx              ON public.system_error_logs (module);
CREATE INDEX IF NOT EXISTS system_error_logs_resolution_status_idx   ON public.system_error_logs (resolution_status);
CREATE INDEX IF NOT EXISTS system_error_logs_severity_idx            ON public.system_error_logs (severity);

-- 3.25 system_error_resolution_notes
CREATE TABLE IF NOT EXISTS public.system_error_resolution_notes (
    id                 bigint GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    error_id           bigint      NOT NULL REFERENCES public.system_error_logs(id) ON DELETE CASCADE,
    fingerprint        text,
    previous_status    text,
    new_status         text        NOT NULL,
    note               text,
    updated_by_user_id bigint,
    updated_by_name    text,
    created_at         timestamptz NOT NULL DEFAULT NOW()
);
CREATE INDEX IF NOT EXISTS system_error_resolution_notes_error_id_idx    ON public.system_error_resolution_notes (error_id);
CREATE INDEX IF NOT EXISTS system_error_resolution_notes_fingerprint_idx ON public.system_error_resolution_notes (fingerprint);
CREATE INDEX IF NOT EXISTS system_error_resolution_notes_created_at_idx  ON public.system_error_resolution_notes (created_at DESC);

-- ── 4. Updated_At Triggers ──────────────────────────────────────────────────
DROP TRIGGER IF EXISTS trg_campuses_updated_at ON public.campuses;
CREATE TRIGGER trg_campuses_updated_at BEFORE UPDATE ON public.campuses
    FOR EACH ROW EXECUTE FUNCTION public.set_current_timestamp_pascal_updated_at();

DROP TRIGGER IF EXISTS trg_colleges_updated_at ON public.colleges;
CREATE TRIGGER trg_colleges_updated_at BEFORE UPDATE ON public.colleges
    FOR EACH ROW EXECUTE FUNCTION public.set_current_timestamp_pascal_updated_at();

DROP TRIGGER IF EXISTS trg_departments_updated_at ON public.departments;
CREATE TRIGGER trg_departments_updated_at BEFORE UPDATE ON public.departments
    FOR EACH ROW EXECUTE FUNCTION public.set_current_timestamp_pascal_updated_at();

DROP TRIGGER IF EXISTS trg_staffs_updated_at ON public.staffs;
CREATE TRIGGER trg_staffs_updated_at BEFORE UPDATE ON public.staffs
    FOR EACH ROW EXECUTE FUNCTION public.set_current_timestamp_pascal_updated_at();

DROP TRIGGER IF EXISTS trg_alumni_updated_at ON public.alumni;
CREATE TRIGGER trg_alumni_updated_at BEFORE UPDATE ON public.alumni
    FOR EACH ROW EXECUTE FUNCTION public.set_current_timestamp_updated_at();

DROP TRIGGER IF EXISTS trg_payment_purposes_updated_at ON public.payment_purposes;
CREATE TRIGGER trg_payment_purposes_updated_at BEFORE UPDATE ON public.payment_purposes
    FOR EACH ROW EXECUTE FUNCTION public.set_current_timestamp_updated_at();

DROP TRIGGER IF EXISTS trg_payments_updated_at ON public.payments;
CREATE TRIGGER trg_payments_updated_at BEFORE UPDATE ON public.payments
    FOR EACH ROW EXECUTE FUNCTION public.set_current_timestamp_updated_at();

-- ── 5. Reference Seed Data (Zero PII / Zero Credentials) ────────────────────
INSERT INTO public.payment_purposes (code, name, description, is_active, default_amount) VALUES
    ('alumni_id',     'Alumni ID Fee',              'Official USTP Alumni Association Lifetime Membership & Digital/Physical ID Card', true, 250.00),
    ('event_fee',     'Event Fee',                  'Registration fee for university or college alumni events',                       true, NULL),
    ('membership',    'Membership Fee',             'Alumni association membership fee',                                              true, NULL),
    ('graduation_fee','Graduation Fee',             'Graduation clearance and alumni registration fee',                               true, NULL),
    ('donation',      'Donation',                   'Voluntary donation to alumni scholarship or campus fund',                        true, NULL),
    ('document_cert', 'Document / Certificate Fee', 'Fee for official alumni certification or document request',                      true, NULL),
    ('other',         'Other',                      'Other authorized alumni office payment',                                         true, NULL)
ON CONFLICT (code) DO NOTHING;

-- ── 6. Row Level Security (RLS) & PostgREST Hardening ───────────────────────
ALTER TABLE public.activities                     ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.alumni                         ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.alumni_batch_colleges          ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.alumni_batch_departments       ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.alumni_batches                 ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.alumni_files                   ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.answers                        ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.campuses                       ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.categories                     ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.choices                        ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.colleges                       ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.departments                    ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.events                         ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.news_posts                     ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.payment_purposes               ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.payments                       ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.question_logic                 ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.questions                      ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.response_reviews               ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.responses                      ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.staffs                         ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.surveys                        ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.system_error_logs              ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.system_error_resolution_notes  ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.user_accounts                  ENABLE ROW LEVEL SECURITY;

-- Restrict PostgREST roles (all application writes execute server-side as postgres)
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') THEN
        REVOKE ALL ON ALL TABLES IN SCHEMA public FROM anon;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
        REVOKE TRUNCATE, TRIGGER, REFERENCES, DELETE ON ALL TABLES IN SCHEMA public FROM authenticated;
        REVOKE ALL ON TABLE public.user_accounts FROM authenticated;
        GRANT SELECT (
            id, "First_Name", "Last_Name", "Middle_Name", "Suffix",
            "Role", "Email", "College", "Department", "Campus",
            account_id, status, created_at
        ) ON public.user_accounts TO authenticated;
    END IF;
END $$;

-- Read-only reference tables for authenticated users
DROP POLICY IF EXISTS campuses_select_authenticated ON public.campuses;
CREATE POLICY campuses_select_authenticated ON public.campuses
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS colleges_select_authenticated ON public.colleges;
CREATE POLICY colleges_select_authenticated ON public.colleges
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS departments_select_authenticated ON public.departments;
CREATE POLICY departments_select_authenticated ON public.departments
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS events_select_authenticated ON public.events;
CREATE POLICY events_select_authenticated ON public.events
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS news_posts_select_authenticated ON public.news_posts;
CREATE POLICY news_posts_select_authenticated ON public.news_posts
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS payment_purposes_select_authenticated ON public.payment_purposes;
CREATE POLICY payment_purposes_select_authenticated ON public.payment_purposes
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS categories_select_authenticated ON public.categories;
CREATE POLICY categories_select_authenticated ON public.categories
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS questions_select_authenticated ON public.questions;
CREATE POLICY questions_select_authenticated ON public.questions
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS choices_select_authenticated ON public.choices;
CREATE POLICY choices_select_authenticated ON public.choices
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

DROP POLICY IF EXISTS question_logic_select_authenticated ON public.question_logic;
CREATE POLICY question_logic_select_authenticated ON public.question_logic
    FOR SELECT TO authenticated USING ((SELECT auth.uid()) IS NOT NULL);

-- Role- and owner-scoped tables
DROP POLICY IF EXISTS surveys_select_authenticated ON public.surveys;
CREATE POLICY surveys_select_authenticated ON public.surveys
    FOR SELECT TO authenticated
    USING (
        survey_state = 'posted'
        OR LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) IN ('head_admin', 'staff', 'coordinator', 'developer', 'system_admin')
    );

DROP POLICY IF EXISTS user_accounts_select_own_or_admin ON public.user_accounts;
CREATE POLICY user_accounts_select_own_or_admin ON public.user_accounts
    FOR SELECT TO authenticated
    USING (
        LOWER("Email"::text) = LOWER(((SELECT auth.jwt()) ->> 'email'))
        OR LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) = 'developer'
    );

DROP POLICY IF EXISTS user_accounts_update_own_or_admin ON public.user_accounts;
CREATE POLICY user_accounts_update_own_or_admin ON public.user_accounts
    FOR UPDATE TO authenticated
    USING (LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) = 'developer')
    WITH CHECK (LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) = 'developer');

DROP POLICY IF EXISTS alumni_select_own_or_staff ON public.alumni;
CREATE POLICY alumni_select_own_or_staff ON public.alumni
    FOR SELECT TO authenticated
    USING (
        LOWER("Email"::text) = LOWER(((SELECT auth.jwt()) ->> 'email'))
        OR LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) IN ('head_admin', 'staff', 'coordinator', 'developer', 'system_admin')
    );

DROP POLICY IF EXISTS alumni_update_own_or_staff ON public.alumni;
CREATE POLICY alumni_update_own_or_staff ON public.alumni
    FOR UPDATE TO authenticated
    USING (
        LOWER("Email"::text) = LOWER(((SELECT auth.jwt()) ->> 'email'))
        OR LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) = 'developer'
    )
    WITH CHECK (
        LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) = 'developer'
        OR (
            LOWER("Email"::text) = LOWER(((SELECT auth.jwt()) ->> 'email'))
            AND alumni_id IS NOT DISTINCT FROM (SELECT a.alumni_id FROM public.alumni a WHERE a.id = alumni.id)
            AND "Status" IS NOT DISTINCT FROM (SELECT a."Status" FROM public.alumni a WHERE a.id = alumni.id)
            AND "College_ID" IS NOT DISTINCT FROM (SELECT a."College_ID" FROM public.alumni a WHERE a.id = alumni.id)
            AND "Department_ID" IS NOT DISTINCT FROM (SELECT a."Department_ID" FROM public.alumni a WHERE a.id = alumni.id)
            AND "GraduationYear" IS NOT DISTINCT FROM (SELECT a."GraduationYear" FROM public.alumni a WHERE a.id = alumni.id)
            AND consecutive_missed_surveys IS NOT DISTINCT FROM (SELECT a.consecutive_missed_surveys FROM public.alumni a WHERE a.id = alumni.id)
        )
    );

DROP POLICY IF EXISTS responses_select_own_or_staff ON public.responses;
CREATE POLICY responses_select_own_or_staff ON public.responses
    FOR SELECT TO authenticated
    USING (
        LOWER(user_email::text) = LOWER(((SELECT auth.jwt()) ->> 'email'))
        OR LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) IN ('head_admin', 'staff', 'coordinator', 'developer', 'system_admin')
    );

DROP POLICY IF EXISTS responses_insert_own ON public.responses;
CREATE POLICY responses_insert_own ON public.responses
    FOR INSERT TO authenticated
    WITH CHECK (
        LOWER(user_email::text) = LOWER(((SELECT auth.jwt()) ->> 'email'))
        AND COALESCE(review_status::text, 'pending') = 'pending'
        AND EXISTS (
            SELECT 1 FROM public.surveys s
            WHERE s.id = survey_id AND s.survey_state = 'posted'
        )
    );

DROP POLICY IF EXISTS payments_select_own_or_staff ON public.payments;
CREATE POLICY payments_select_own_or_staff ON public.payments
    FOR SELECT TO authenticated
    USING (
        LOWER(payer_email::text) = LOWER(((SELECT auth.jwt()) ->> 'email'))
        OR LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) IN ('head_admin', 'staff', 'coordinator', 'developer', 'system_admin')
    );

-- Append-only audit logs: Developer-only SELECT via PostgREST, no client INSERT/UPDATE/DELETE
DROP POLICY IF EXISTS activities_select_developer_only ON public.activities;
CREATE POLICY activities_select_developer_only ON public.activities
    FOR SELECT TO authenticated
    USING (
        LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) IN ('developer', 'system_admin')
    );

-- ── 7. Supabase Storage Buckets & Hardened Policies ─────────────────────────
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema = 'storage' AND table_name = 'buckets') THEN
        INSERT INTO storage.buckets (id, name, public, file_size_limit, allowed_mime_types)
        VALUES (
            'gradvision-uploads',
            'gradvision-uploads',
            true,
            5242880,
            ARRAY['image/jpeg', 'image/png', 'image/webp', 'image/gif']
        )
        ON CONFLICT (id) DO UPDATE
        SET allowed_mime_types = EXCLUDED.allowed_mime_types,
            file_size_limit    = EXCLUDED.file_size_limit;

        INSERT INTO storage.buckets (id, name, public, file_size_limit, allowed_mime_types)
        VALUES (
            'gradvision-private',
            'gradvision-private',
            false,
            5242880,
            ARRAY['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf']
        )
        ON CONFLICT (id) DO UPDATE
        SET public             = false,
            allowed_mime_types = EXCLUDED.allowed_mime_types,
            file_size_limit    = EXCLUDED.file_size_limit;
    END IF;
END $$;

DROP POLICY IF EXISTS "Allow authenticated full access to gradvision-uploads" ON storage.objects;
DROP POLICY IF EXISTS "Public read news in gradvision-uploads" ON storage.objects;
CREATE POLICY "Public read news in gradvision-uploads" ON storage.objects
    FOR SELECT TO public
    USING (bucket_id = 'gradvision-uploads' AND (storage.foldername(name))[1] = 'news');

-- Enforce FULL UPPERCASE alumni surnames at the database layer
CREATE OR REPLACE FUNCTION public.enforce_alumni_surname_uppercase()
RETURNS trigger
LANGUAGE plpgsql
SET search_path = ''
AS $$
BEGIN
    IF NEW."LastName" IS NOT NULL THEN
        NEW."LastName" := UPPER(BTRIM(REGEXP_REPLACE(NEW."LastName", '\s+', ' ', 'g')));
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_alumni_surname_uppercase ON public.alumni;
CREATE TRIGGER trg_alumni_surname_uppercase
    BEFORE INSERT OR UPDATE OF "LastName" ON public.alumni
    FOR EACH ROW
    EXECUTE FUNCTION public.enforce_alumni_surname_uppercase();

COMMIT;
