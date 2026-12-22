-- System-Wide Input Capitalization & Alumni Surname Uppercase Enforcement
-- Safe, idempotent, non-destructive migration:
--   * Never alters emails, passwords, primary/foreign keys, IDs, or reference numbers.
--   * Standardizes existing alumni surnames to FULL UPPERCASE.
--   * Standardizes existing lowercase person names in user_accounts and abbreviations.
--   * Installs an immutable-search_path PostgreSQL trigger guaranteeing alumni."LastName"
--     is ALWAYS stored in FULL UPPERCASE across all write paths.

-- 1. Standardize existing alumni surnames (FULL UPPERCASE)
UPDATE public.alumni
SET "LastName" = UPPER(BTRIM(REGEXP_REPLACE("LastName", '\s+', ' ', 'g')))
WHERE "LastName" IS NOT NULL
  AND "LastName" <> UPPER(BTRIM(REGEXP_REPLACE("LastName", '\s+', ' ', 'g')));

-- 2. Standardize existing alumni surnames mirrored in user_accounts
UPDATE public.user_accounts
SET "Last_Name" = UPPER(BTRIM(REGEXP_REPLACE("Last_Name", '\s+', ' ', 'g')))
WHERE LOWER(COALESCE("Role", '')) = 'alumni'
  AND "Last_Name" IS NOT NULL
  AND "Last_Name" <> UPPER(BTRIM(REGEXP_REPLACE("Last_Name", '\s+', ' ', 'g')));

-- 3. Standardize fully-lowercase person name fields in user_accounts (e.g. Middle_Name 'balicolon' -> 'Balicolon')
UPDATE public.user_accounts
SET "First_Name" = INITCAP(BTRIM(REGEXP_REPLACE("First_Name", '\s+', ' ', 'g')))
WHERE "First_Name" IS NOT NULL
  AND BTRIM("First_Name") <> ''
  AND "First_Name" = LOWER("First_Name");

UPDATE public.user_accounts
SET "Middle_Name" = INITCAP(BTRIM(REGEXP_REPLACE("Middle_Name", '\s+', ' ', 'g')))
WHERE "Middle_Name" IS NOT NULL
  AND BTRIM("Middle_Name") <> ''
  AND "Middle_Name" = LOWER("Middle_Name");

UPDATE public.user_accounts
SET "Last_Name" = INITCAP(BTRIM(REGEXP_REPLACE("Last_Name", '\s+', ' ', 'g')))
WHERE LOWER(COALESCE("Role", '')) <> 'alumni'
  AND "Last_Name" IS NOT NULL
  AND BTRIM("Last_Name") <> ''
  AND "Last_Name" = LOWER("Last_Name");

-- 4. Standardize campus, college, and department abbreviations to FULL UPPERCASE
UPDATE public.campuses
SET "Abbreviation" = UPPER(BTRIM(REGEXP_REPLACE("Abbreviation", '\s+', ' ', 'g')))
WHERE "Abbreviation" IS NOT NULL
  AND "Abbreviation" <> UPPER(BTRIM(REGEXP_REPLACE("Abbreviation", '\s+', ' ', 'g')));

UPDATE public.colleges
SET "Abbreviation" = UPPER(BTRIM(REGEXP_REPLACE("Abbreviation", '\s+', ' ', 'g')))
WHERE "Abbreviation" IS NOT NULL
  AND "Abbreviation" <> UPPER(BTRIM(REGEXP_REPLACE("Abbreviation", '\s+', ' ', 'g')));

UPDATE public.departments
SET "Abbreviation" = UPPER(BTRIM(REGEXP_REPLACE("Abbreviation", '\s+', ' ', 'g')))
WHERE "Abbreviation" IS NOT NULL
  AND "Abbreviation" <> UPPER(BTRIM(REGEXP_REPLACE("Abbreviation", '\s+', ' ', 'g')));

-- 5. Database-level trigger enforcing FULL UPPERCASE alumni surnames on every INSERT/UPDATE
CREATE OR REPLACE FUNCTION public.enforce_alumni_surname_uppercase()
RETURNS trigger
LANGUAGE plpgsql
SET search_path = ''
AS $$
BEGIN
    IF NEW."LastName" IS NOT NULL THEN
        NEW."LastName" := UPPER(BTRIM(REGEXP_REPLACE(NEW."LastName", '\s+', ' ', 'g')));
    END IF;
    RETURN NEW;
END;
$$;

DROP TRIGGER IF EXISTS trg_alumni_surname_uppercase ON public.alumni;
CREATE TRIGGER trg_alumni_surname_uppercase
    BEFORE INSERT OR UPDATE OF "LastName" ON public.alumni
    FOR EACH ROW
    EXECUTE FUNCTION public.enforce_alumni_surname_uppercase();
