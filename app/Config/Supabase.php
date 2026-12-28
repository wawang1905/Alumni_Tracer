<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class Supabase extends BaseConfig
{
    /**
     * Supabase Project URL (e.g., https://<project_ref>.supabase.co)
     */
    public string $projectUrl = '';

    /**
     * Supabase Publishable / Anon Key for client/public Auth requests
     */
    public string $publishableKey = '';

    /**
     * Supabase Secret / Service Role Key (Server-side only — NEVER expose to client)
     */
    public string $secretKey = '';

    /**
     * Optional Legacy Service Role JWT (eyJ...) for Supabase Storage API when secretKey is an opaque sb_secret_ key
     */
    public string $serviceRoleKey = '';

    /**
     * Supabase Storage Public Bucket Name (used for public news feed media)
     */
    public string $bucketName = 'gradvision-uploads';

    /**
     * Supabase Storage Private Bucket Name for sensitive PII/documents
     * (profile pictures, Digital Alumni ID photos, survey answer images, employment proof).
     * Falls back to $bucketName when unset so existing deployments keep working via authenticated PHP proxy streaming.
     */
    public string $privateBucketName = '';

    /**
     * Enable Supabase Auth integration
     */
    public bool $authEnabled = true;

    /**
     * Enable Supabase Storage integration (can be disabled in automated tests)
     */
    public bool $storageEnabled = true;

    /**
     * Pure Supabase Auth mode (set to false to disable local MySQL password fallback).
     */
    public bool $authSyncFallback = false;

    /**
     * How often (in seconds) the Auth Filter should re-verify the access token
     * with Supabase's /auth/v1/user endpoint.
     */
    public int $verifyTokenIntervalSeconds = 300;

    /**
     * HTTP timeout (in seconds) for Supabase Auth REST API requests.
     */
    public int $httpTimeoutSeconds = 10;

    public function __construct()
    {
        parent::__construct();

        $this->projectUrl = rtrim(trim((string) $this->readEnv('supabase.projectUrl', $this->projectUrl)), '/');
        $this->publishableKey = trim((string) $this->readEnv('supabase.publishableKey', $this->readEnv('supabase.anonKey', $this->publishableKey)));
        $this->secretKey = trim((string) $this->readEnv(
            'supabase.secretKey',
            env('SUPABASE_SECRET_KEY') ?? $this->secretKey
        ));
        $this->serviceRoleKey = trim((string) $this->readEnv(
            'supabase.serviceRoleKey',
            env('SUPABASE_SERVICE_ROLE_KEY') ?? $this->serviceRoleKey
        ));
        $this->bucketName = trim((string) $this->readEnv('supabase.bucketName', $this->bucketName));
        $this->privateBucketName = trim((string) $this->readEnv(
            'supabase.privateBucketName',
            env('SUPABASE_PRIVATE_BUCKET') ?? $this->privateBucketName
        ));
        $this->authEnabled = filter_var($this->readEnv('supabase.authEnabled', true), FILTER_VALIDATE_BOOLEAN);
        $this->storageEnabled = filter_var($this->readEnv('supabase.storageEnabled', true), FILTER_VALIDATE_BOOLEAN);
        $this->authSyncFallback = filter_var($this->readEnv('supabase.authSyncFallback', false), FILTER_VALIDATE_BOOLEAN);
        $this->verifyTokenIntervalSeconds = max(30, (int) $this->readEnv('supabase.verifyTokenIntervalSeconds', 300));
        $this->httpTimeoutSeconds = max(3, (int) $this->readEnv('supabase.httpTimeoutSeconds', 10));
    }

    private function readEnv(string $dotKey, mixed $default = null): mixed
    {
        $underscoreKey = str_replace('.', '_', $dotKey);

        return env($dotKey) ?? env($underscoreKey) ?? $default;
    }

    /**
     * Returns the API key to use for standard Auth endpoints (/auth/v1/token, /auth/v1/user, etc.)
     */
    public function getClientApiKey(): string
    {
        return $this->publishableKey;
    }

    /**
     * Returns the bucket name used for private/sensitive documents.
     */
    public function getPrivateBucketName(): string
    {
        return $this->privateBucketName !== '' ? $this->privateBucketName : $this->bucketName;
    }

    /**
     * Returns whether Supabase Auth is configured with a URL and key.
     */
    public function isConfigured(): bool
    {
        return $this->authEnabled && $this->projectUrl !== '' && $this->getClientApiKey() !== '';
    }
}

