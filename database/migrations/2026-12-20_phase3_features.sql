-- Phase 3 Schema Additions (PostgreSQL / Supabase)
-- Run in Supabase SQL Editor. All statements are idempotent (safe to re-run).

-- 1. Configurable Digital Alumni ID association & signatory metadata per campus
ALTER TABLE public.campuses
    ADD COLUMN IF NOT EXISTS alumni_assoc_name VARCHAR(160) NULL,
    ADD COLUMN IF NOT EXISTS id_signatory_name VARCHAR(160) NULL,
    ADD COLUMN IF NOT EXISTS id_signatory_title VARCHAR(160) NULL;

-- 2. Automated Active / Inactive alumni tracer tracking (4 consecutive missed surveys)
ALTER TABLE public.alumni
    ADD COLUMN IF NOT EXISTS consecutive_missed_surveys INTEGER NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS last_inactivity_check_at TIMESTAMPTZ NULL;

ALTER TABLE public.surveys
    ADD COLUMN IF NOT EXISTS inactivity_processed_at TIMESTAMPTZ NULL;

-- 3. Survey response verification status (pending | approved | rejected | needs_revision)
ALTER TABLE public.responses
    ADD COLUMN IF NOT EXISTS review_status VARCHAR(32) NOT NULL DEFAULT 'pending';

-- 4. Explicit analytics key for canonical employability mapping
ALTER TABLE public.questions
    ADD COLUMN IF NOT EXISTS analytics_key VARCHAR(64) NULL;

-- 5. Helpful indexes for performance
CREATE INDEX IF NOT EXISTS idx_questions_analytics_key
    ON public.questions (analytics_key)
    WHERE analytics_key IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_alumni_missed_surveys
    ON public.alumni (consecutive_missed_surveys)
    WHERE consecutive_missed_surveys > 0;

CREATE INDEX IF NOT EXISTS idx_responses_survey_batch_email
    ON public.responses (survey_id, survey_number, LOWER(user_email));
