-- ============================================================================
-- Migration: Campus-Based Survey Ownership & Visibility Isolation
-- Compatible with: Supabase PostgreSQL
-- Safe & Idempotent: Preserves all existing surveys and responses.
--   - Adds campus_id FK -> public.campuses("Campus_ID") + index.
--   - Backfills campus_id ONLY when an existing survey has unambiguous campus
--     ownership derived from its responses (COUNT(DISTINCT campus_id) = 1).
--   - Surveys with 0 responses or multi-campus responses remain campus_id NULL
--     so no survey is assigned to an arbitrary campus.
-- ============================================================================

ALTER TABLE public.surveys
    ADD COLUMN IF NOT EXISTS campus_id bigint NULL
    REFERENCES public.campuses("Campus_ID")
    ON DELETE SET NULL
    ON UPDATE CASCADE;

CREATE INDEX IF NOT EXISTS surveys_campus_id_idx
    ON public.surveys (campus_id);

-- Safe, unambiguous backfill for legacy surveys based on existing responses
WITH response_campuses AS (
    SELECT
        r.survey_id,
        COALESCE(c."Campus_ID", ua."Campus") AS derived_campus_id
    FROM public.responses r
    LEFT JOIN public.alumni a
        ON (r.user_email IS NOT NULL AND LOWER(a."Email") = LOWER(r.user_email))
        OR (r.user_id IS NOT NULL AND a.alumni_id = r.user_id)
    LEFT JOIN public.colleges c
        ON c."College_ID" = a."College_ID"
    LEFT JOIN public.user_accounts ua
        ON (r.user_email IS NOT NULL AND LOWER(ua."Email") = LOWER(r.user_email))
        OR (r.user_id IS NOT NULL AND ua.account_id = r.user_id)
    WHERE COALESCE(c."Campus_ID", ua."Campus") IS NOT NULL
),
unambiguous_surveys AS (
    SELECT
        survey_id,
        MIN(derived_campus_id) AS single_campus_id
    FROM response_campuses
    GROUP BY survey_id
    HAVING COUNT(DISTINCT derived_campus_id) = 1
)
UPDATE public.surveys s
SET campus_id = u.single_campus_id
FROM unambiguous_surveys u
WHERE s.id = u.survey_id
  AND s.campus_id IS NULL;
