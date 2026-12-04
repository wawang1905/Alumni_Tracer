-- Add optional suffix column to public.alumni
-- Safe to run multiple times (idempotent); preserves all existing alumni records with NULL suffix

ALTER TABLE public.alumni
    ADD COLUMN IF NOT EXISTS suffix VARCHAR(20) DEFAULT NULL;
