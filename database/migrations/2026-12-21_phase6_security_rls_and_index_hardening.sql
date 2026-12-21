-- =============================================================================
-- Phase 6: Security Hardening, Missing ENUM Values, RLS Initplan & Index Cleanup
-- Date: 2026-12-21
-- Target: Supabase PostgreSQL 17 (public schema + storage schema)
-- =============================================================================

-- 1. Ensure all ENUM values required by Survey Review & Activity Logging exist on public
ALTER TYPE public.response_review_status ADD VALUE IF NOT EXISTS 'approved';
ALTER TYPE public.response_review_status ADD VALUE IF NOT EXISTS 'rejected';
ALTER TYPE public.response_review_decision ADD VALUE IF NOT EXISTS 'pending';
ALTER TYPE public.response_review_decision ADD VALUE IF NOT EXISTS 'approved';
ALTER TYPE public.response_review_decision ADD VALUE IF NOT EXISTS 'rejected';
ALTER TYPE public.activity_user_type ADD VALUE IF NOT EXISTS 'coordinator';
ALTER TYPE public.activity_user_type ADD VALUE IF NOT EXISTS 'developer';

BEGIN;

-- 2. Remove dangerous public.clear_all_database_data() RPC and lock function search_path
DROP FUNCTION IF EXISTS public.clear_all_database_data();
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = 'set_updated_at_timestamp') THEN
        ALTER FUNCTION public.set_updated_at_timestamp() SET search_path = '';
    END IF;
    IF EXISTS (SELECT 1 FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = 'set_updated_at_titlecase') THEN
        ALTER FUNCTION public.set_updated_at_titlecase() SET search_path = '';
    END IF;
END $$;

-- 3. Lock down PostgREST Data API privileges (all app writes run server-side as postgres)
REVOKE ALL ON ALL TABLES IN SCHEMA public FROM anon;
REVOKE TRUNCATE, TRIGGER, REFERENCES, DELETE ON ALL TABLES IN SCHEMA public FROM authenticated;
REVOKE ALL ON TABLE public.user_accounts FROM authenticated;
GRANT SELECT (
    id, "First_Name", "Last_Name", "Middle_Name", "Suffix",
    "Role", "Email", "College", "Department", "Campus",
    account_id, status, created_at
) ON public.user_accounts TO authenticated;

-- 4. Tighten RLS policies and optimize auth.jwt() initplans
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
    USING (
        LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) = 'developer'
    )
    WITH CHECK (
        LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) = 'developer'
    );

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

DROP POLICY IF EXISTS surveys_select_authenticated ON public.surveys;
CREATE POLICY surveys_select_authenticated ON public.surveys
    FOR SELECT TO authenticated
    USING (
        survey_state = 'posted'
        OR LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) IN ('head_admin', 'staff', 'coordinator', 'developer', 'system_admin')
    );

-- 5. Remove duplicate unvalidated FK and duplicate indexes; add missing events FK indexes
ALTER TABLE public.responses DROP CONSTRAINT IF EXISTS fk_responses_user_account;

DROP INDEX IF EXISTS public.idx_category;
DROP INDEX IF EXISTS public.idx_user_id;
DROP INDEX IF EXISTS public.idx_user_type;
DROP INDEX IF EXISTS public.idx_alumni_college;
DROP INDEX IF EXISTS public.idx_alumni_department;
DROP INDEX IF EXISTS public.idx_graduation_year;
DROP INDEX IF EXISTS public.idx_status;
DROP INDEX IF EXISTS public.idx_alumni_files_alumni;
DROP INDEX IF EXISTS public.idx_answers_choice_id;
DROP INDEX IF EXISTS public.idx_answers_question_id;
DROP INDEX IF EXISTS public.idx_answers_response_id;
DROP INDEX IF EXISTS public.idx_categories_survey_id;
DROP INDEX IF EXISTS public.idx_choices_question_id;
DROP INDEX IF EXISTS public.idx_colleges_campus_id;
DROP INDEX IF EXISTS public.idx_departments_campus_id;
DROP INDEX IF EXISTS public.idx_payments_campus_id;
DROP INDEX IF EXISTS public.idx_payments_college_id;
DROP INDEX IF EXISTS public.idx_payments_created_at;
DROP INDEX IF EXISTS public.idx_payments_payment_purpose_id;
DROP INDEX IF EXISTS public.idx_payments_payment_type;
DROP INDEX IF EXISTS public.idx_payments_status;
DROP INDEX IF EXISTS public.idx_question_logic_choice_id;
DROP INDEX IF EXISTS public.idx_question_logic_question_id;
DROP INDEX IF EXISTS public.idx_question_logic_target_category_id;
DROP INDEX IF EXISTS public.idx_questions_category;
DROP INDEX IF EXISTS public.idx_response_reviews_response_id;
DROP INDEX IF EXISTS public.idx_response_reviews_reviewer_id;
DROP INDEX IF EXISTS public.idx_responses_user_id;
DROP INDEX IF EXISTS public.idx_staffs_campus;
DROP INDEX IF EXISTS public.idx_staffs_college;
DROP INDEX IF EXISTS public.idx_staffs_department;
DROP INDEX IF EXISTS public.idx_user_accounts_account_id;
DROP INDEX IF EXISTS public.idx_alumni_lower_email;
DROP INDEX IF EXISTS public.idx_surveys_campus_id;

CREATE INDEX IF NOT EXISTS events_college_id_idx ON public.events (college_id);
CREATE INDEX IF NOT EXISTS events_department_id_idx ON public.events (department_id);
CREATE INDEX IF NOT EXISTS events_posted_by_idx ON public.events (posted_by);

-- 6. Harden Supabase Storage policies and private bucket MIME restrictions
DROP POLICY IF EXISTS "Allow authenticated full access to gradvision-uploads" ON storage.objects;
DROP POLICY IF EXISTS "Public read news in gradvision-uploads" ON storage.objects;
CREATE POLICY "Public read news in gradvision-uploads" ON storage.objects
    FOR SELECT TO public
    USING (bucket_id = 'gradvision-uploads' AND (storage.foldername(name))[1] = 'news');

UPDATE storage.buckets
SET allowed_mime_types = ARRAY['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'application/pdf']
WHERE id = 'gradvision-private';

COMMIT;
