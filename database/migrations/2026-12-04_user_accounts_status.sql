-- Add account status column to user_accounts for Activate/Deactivate coordinator support
-- Safe to run multiple times (idempotent)

ALTER TABLE public.user_accounts
    ADD COLUMN IF NOT EXISTS status VARCHAR(20) NOT NULL DEFAULT 'Active';

UPDATE public.user_accounts
SET status = 'Active'
WHERE status IS NULL OR TRIM(status) = '';
