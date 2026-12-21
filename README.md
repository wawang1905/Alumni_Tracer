# USTP Alumni Tracer System

A multi-campus Alumni Tracer, Survey, Events, News, and Fee Management platform built for the University of Science and Technology of Southern Philippines (USTP).

## Architecture & Tech Stack

- **Backend:** PHP 8.2+ with CodeIgniter 4.7
- **Database & Cloud Services:** Supabase PostgreSQL, Supabase GoTrue Auth, and Supabase Storage
- **Frontend:** Vanilla HTML/CSS/JavaScript with Chart.js
- **Document & Image Processing:** PhpSpreadsheet (XLSX/CSV), Dompdf (PDF), PhpWord (DOCX), and PHP GD
- **Roles:** Developer (`developer`), Head Admin (`head_admin`), College/Department Coordinator (`coordinator`), and Alumni (`alumni`)

## Prerequisites

- PHP 8.2+ with extensions: `intl`, `mbstring`, `json`, `curl`, `gd`, `pgsql`, `pdo_pgsql`, `zip`, `xml`, `fileinfo`
- Composer 2.x
- Apache (XAMPP / Docker) pointing its DocumentRoot to `public/`
- A configured Supabase project (PostgreSQL database, Auth, and Storage)

## Local Setup

1. Install PHP dependencies:
   ```bash
   composer install
   ```
2. Copy `env` (or `.env.example`) to `.env` and configure:
   - `app.baseURL`
   - `encryption.key`
   - `database.default.*` (PostgreSQL / Supabase connection details)
   - `SUPABASE_URL`, `SUPABASE_ANON_KEY`, `SUPABASE_SERVICE_ROLE_KEY`, `SUPABASE_STORAGE_BUCKET`
   - Mail / OTP provider credentials and optional `GEMINI_API_KEY` for Alumni ID portrait validation
3. Apply PostgreSQL migrations in `database/supabase_full_migration.sql` and `database/migrations/` to your Supabase database.
4. Point your web server's document root to `public/` (or run `php spark serve` for local development).

## Docker Deployment

Build and run the PHP 8.2 + Apache container:
```bash
docker build -t ustp-alumni-tracer .
docker run -p 8080:80 --env-file .env ustp-alumni-tracer
```

## Security & Privacy Notes

- Never commit `.env`, database SQL dumps (`writable/backups/`), or uploaded user PII (`writable/uploads/`).
- Provision initial Developer / Head Admin accounts through Supabase Auth and protected database setup rather than committed seed scripts.

## Testing

```bash
composer test
```
