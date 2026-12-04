-- ============================================================================
-- Migration: Add Publication Timestamp (created_at) to public.events
-- Compatible with: Supabase PostgreSQL
-- Safe & Idempotent: Preserves all existing event records.
-- ============================================================================

ALTER TABLE public.events
    ADD COLUMN IF NOT EXISTS created_at timestamptz NULL DEFAULT NOW();

CREATE INDEX IF NOT EXISTS events_created_at_idx
    ON public.events (created_at DESC);
