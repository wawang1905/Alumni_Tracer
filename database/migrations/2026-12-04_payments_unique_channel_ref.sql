-- ============================================================================
-- Migration: Unique Electronic Payment Reference Number per Payment Method
-- Compatible with: Supabase PostgreSQL
-- Safe & Idempotent:
--   - Prevents duplicate GCash / Bank Transfer / Maya / Online Portal reference
--     numbers even under concurrent submissions.
--   - Partial index ignores NULL / empty values so Cash payments remain unaffected.
-- ============================================================================

CREATE UNIQUE INDEX IF NOT EXISTS idx_payments_method_channel_ref_unique
    ON public.payments (payment_method, LOWER(TRIM(channel_reference)))
    WHERE channel_reference IS NOT NULL AND TRIM(channel_reference) <> '';
