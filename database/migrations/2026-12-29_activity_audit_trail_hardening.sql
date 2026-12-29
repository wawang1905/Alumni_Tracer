-- =============================================================================
-- System-Wide Activity Logging & Audit Trail Hardening
-- Date: 2026-12-29
-- Target: Supabase PostgreSQL 17 (public.activities)
-- Safe, idempotent, preserves all historical activity records.
-- =============================================================================

-- 1. Ensure 'guest' and 'system' values exist on public.activity_user_type ENUM
--    (Previously failed logins passing user_type='guest' were rejected by Postgres)
ALTER TYPE public.activity_user_type ADD VALUE IF NOT EXISTS 'guest';
ALTER TYPE public.activity_user_type ADD VALUE IF NOT EXISTS 'system';

BEGIN;

-- 2. Add structured audit classification & request-context columns (non-destructive)
ALTER TABLE public.activities
    ADD COLUMN IF NOT EXISTS event_type  text        NOT NULL DEFAULT 'action',
    ADD COLUMN IF NOT EXISTS http_method varchar(16),
    ADD COLUMN IF NOT EXISTS route       text,
    ADD COLUMN IF NOT EXISTS page        text;

-- Backfill event_type for existing historical rows (only where still default 'action')
UPDATE public.activities
SET event_type = CASE
    WHEN LOWER(COALESCE(status, 'success')) = 'blocked'
      OR LOWER(COALESCE(module, category, '')) IN ('security', 'high_risk_deletion')
      THEN 'security'
    WHEN LOWER(COALESCE(module, category, '')) IN ('auth', 'authentication')
      THEN 'auth'
    WHEN LOWER(COALESCE(module, category, '')) = 'navigation'
      THEN 'navigation'
    WHEN LOWER(COALESCE(user_role, user_type::text, '')) = 'system'
      OR LOWER(COALESCE(module, category, '')) IN ('system', 'inactivity', 'monitoring')
      THEN 'system'
    ELSE 'action'
END
WHERE event_type = 'action';

-- 3. Add composite and targeted B-tree indexes for fast server-side filtering & pagination
CREATE INDEX IF NOT EXISTS activities_created_at_id_desc_idx
    ON public.activities (created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS activities_role_status_created_idx
    ON public.activities (user_role, status, created_at DESC);
CREATE INDEX IF NOT EXISTS activities_event_type_created_idx
    ON public.activities (event_type, created_at DESC);
CREATE INDEX IF NOT EXISTS activities_module_created_idx
    ON public.activities (module, created_at DESC);
CREATE INDEX IF NOT EXISTS activities_ip_address_idx
    ON public.activities (ip_address);

-- 4. Enforce append-only immutability & Developer-only RLS on public.activities
ALTER TABLE public.activities ENABLE ROW LEVEL SECURITY;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') THEN
        REVOKE ALL ON TABLE public.activities FROM anon;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
        REVOKE INSERT, UPDATE, DELETE, TRUNCATE, TRIGGER, REFERENCES ON TABLE public.activities FROM authenticated;
        GRANT SELECT ON TABLE public.activities TO authenticated;
    END IF;
END $$;

DROP POLICY IF EXISTS activities_select_developer_only ON public.activities;
CREATE POLICY activities_select_developer_only ON public.activities
    FOR SELECT TO authenticated
    USING (
        LOWER(COALESCE(((SELECT auth.jwt()) -> 'app_metadata' ->> 'role'), '')) IN ('developer', 'system_admin')
    );

COMMIT;
