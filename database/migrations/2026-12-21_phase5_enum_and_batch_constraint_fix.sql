-- ============================================================================
-- Phase 5 Schema Reconciliation: Survey Review ENUMs, Multi-Batch Constraint,
-- and Payment Channel Reference Unique Index
-- Safe to run multiple times (idempotent) in Supabase SQL Editor.
-- ============================================================================

-- 1. Ensure both response_review_status (responses.review_status) and
--    response_review_decision (response_reviews.review_status) support the
--    full Phase 3 coordinator verification workflow (pending/approved/rejected/needs_revision).
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'response_review_status') THEN
        IF NOT EXISTS (SELECT 1 FROM pg_enum e JOIN pg_type t ON t.oid = e.enumtypid WHERE t.typname = 'response_review_status' AND e.enumlabel = 'approved') THEN
            ALTER TYPE public.response_review_status ADD VALUE 'approved';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_enum e JOIN pg_type t ON t.oid = e.enumtypid WHERE t.typname = 'response_review_status' AND e.enumlabel = 'rejected') THEN
            ALTER TYPE public.response_review_status ADD VALUE 'rejected';
        END IF;
    END IF;

    IF EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typname = 'response_review_decision') THEN
        IF NOT EXISTS (SELECT 1 FROM pg_enum e JOIN pg_type t ON t.oid = e.enumtypid WHERE t.typname = 'response_review_decision' AND e.enumlabel = 'pending') THEN
            ALTER TYPE public.response_review_decision ADD VALUE 'pending';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_enum e JOIN pg_type t ON t.oid = e.enumtypid WHERE t.typname = 'response_review_decision' AND e.enumlabel = 'approved') THEN
            ALTER TYPE public.response_review_decision ADD VALUE 'approved';
        END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_enum e JOIN pg_type t ON t.oid = e.enumtypid WHERE t.typname = 'response_review_decision' AND e.enumlabel = 'rejected') THEN
            ALTER TYPE public.response_review_decision ADD VALUE 'rejected';
        END IF;
    END IF;
END $$;

-- 2. Drop legacy unique_response_per_survey (survey_id, user_email) which blocks
--    multi-batch submissions after nextBatch(); retain unique_response_per_batch
--    on (survey_id, survey_number, user_email).
ALTER TABLE public.responses
    DROP CONSTRAINT IF EXISTS unique_response_per_survey;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conname = 'unique_response_per_batch'
          AND conrelid = 'public.responses'::regclass
    ) THEN
        ALTER TABLE public.responses
            ADD CONSTRAINT unique_response_per_batch UNIQUE (survey_id, survey_number, user_email);
    END IF;
END $$;

-- 3. Migrate runtime payment channel reference uniqueness index to migration SQL.
CREATE UNIQUE INDEX IF NOT EXISTS idx_payments_method_channel_ref_unique
    ON public.payments (payment_method, LOWER(TRIM(channel_reference)))
    WHERE channel_reference IS NOT NULL AND TRIM(channel_reference) <> '';
