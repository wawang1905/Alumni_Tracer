-- Enforce mandatory first-login password change for Head Admin and Coordinator accounts
-- Safe to run multiple times (idempotent)

ALTER TABLE public.user_accounts
    ADD COLUMN IF NOT EXISTS must_change_password boolean NOT NULL DEFAULT false;

COMMENT ON COLUMN public.user_accounts.must_change_password IS 'When true, Head Admin and Coordinator accounts must set a new personal password immediately after first-time sign-in.';
