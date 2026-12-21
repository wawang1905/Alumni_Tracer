-- RA 10173 Data Privacy Act Informed Consent timestamp on alumni records.
-- Run this migration on your Supabase PostgreSQL database.

ALTER TABLE public.alumni
    ADD COLUMN IF NOT EXISTS consent_accepted_at TIMESTAMPTZ NULL;

COMMENT ON COLUMN public.alumni.consent_accepted_at IS
    'Timestamp when the alumnus accepted the RA 10173 Data Privacy Notice & Informed Consent (registration or survey submission).';

-- Recommended Supabase Storage Private Bucket setup (run in Supabase Dashboard -> Storage or SQL Editor):
-- 1. Create a PRIVATE bucket named `gradvision-private` (public = false) for sensitive PII documents:
--    profile_pictures/*, AlumniCardPicture/*, survey_answers/*, employment_proof/*
-- 2. Set `supabase.privateBucketName = gradvision-private` in `.env` (keep `supabase.bucketName = gradvision-uploads` for public news images).
-- 3. Ensure `storage.objects` in `gradvision-private` has NO public/anon SELECT policy so files are served solely through authenticated server-side endpoints or short-lived signed URLs.
