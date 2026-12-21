<?php

namespace App\Services;

use CodeIgniter\HTTP\Files\UploadedFile;
use Config\Supabase;

class SupabaseStorageService
{
    private Supabase $config;

    public function __construct(?Supabase $config = null)
    {
        $this->config = $config ?? config('Supabase');
    }

    public function isConfigured(): bool
    {
        return $this->config->storageEnabled
            && $this->config->projectUrl !== ''
            && ($this->config->serviceRoleKey !== '' || $this->config->secretKey !== '' || $this->config->publishableKey !== '')
            && $this->config->bucketName !== ''
            && function_exists('curl_init');
    }

    /**
     * Builds valid Supabase Storage auth headers.
     * Supabase Storage requires a compact JWT in Authorization: Bearer <jwt>.
     * Priority:
     *   1. serviceRoleKey (eyJ...) if configured
     *   2. secretKey if it is a JWT (eyJ...)
     *   3. Logged-in user's Supabase Auth session access_token JWT + apikey
     *   4. Fallback to secretKey
     *
     * @return list<string>
     */
    private function buildAuthHeaders(?string $contentType = null, ?bool $upsert = null): array
    {
        $serviceRoleJwt = $this->config->serviceRoleKey;
        $secretKey = $this->config->secretKey;
        $publishableKey = $this->config->publishableKey;

        $bearerToken = '';
        $apiKey = $secretKey !== '' ? $secretKey : $publishableKey;

        if ($serviceRoleJwt !== '' && substr_count($serviceRoleJwt, '.') === 2) {
            $bearerToken = $serviceRoleJwt;
            $apiKey = $serviceRoleJwt;
        } elseif ($secretKey !== '' && substr_count($secretKey, '.') === 2) {
            $bearerToken = $secretKey;
            $apiKey = $secretKey;
        } elseif ($secretKey !== '') {
            // Opaque Supabase secret key (sb_secret_...) is translated by Supabase API Gateway
            // into a short-lived service_role token; never fall back to an end-user JWT when configured.
            $bearerToken = $secretKey;
            $apiKey = $secretKey;
        } else {
            $sessionToken = trim((string) (session('supabase_session.access_token') ?? ''));
            if ($sessionToken !== '' && substr_count($sessionToken, '.') === 2) {
                $bearerToken = $sessionToken;
                $apiKey = $publishableKey !== '' ? $publishableKey : $secretKey;
            } else {
                $bearerToken = $apiKey;
            }
        }

        $headers = [
            'Authorization: Bearer ' . $bearerToken,
            'apikey: ' . $apiKey,
        ];

        if ($contentType !== null) {
            $headers[] = 'Content-Type: ' . $contentType;
        }
        if ($upsert !== null) {
            $headers[] = 'x-upsert: ' . ($upsert ? 'true' : 'false');
        }

        return $headers;
    }

    public function getBucketName(): string
    {
        return $this->config->bucketName;
    }

    public function getPrivateBucketName(): string
    {
        return $this->config->getPrivateBucketName();
    }

    public function isSupabaseReference(?string $storedPath): bool
    {
        if (! is_string($storedPath)) {
            return false;
        }
        $trimmed = trim($storedPath);

        return str_starts_with($trimmed, 'supabase:') || str_starts_with($trimmed, 'supabase-private:');
    }

    public function isPrivateReference(?string $storedPath): bool
    {
        return is_string($storedPath) && str_starts_with(trim($storedPath), 'supabase-private:');
    }

    /**
     * Resolves bucket name and object path from a stored reference.
     *
     * @return array{bucket: string, objectPath: string, private: bool}
     */
    public function extractBucketAndObjectPath(string $storedPath): array
    {
        $trimmed = trim($storedPath);
        if (str_starts_with($trimmed, 'supabase-private:')) {
            return [
                'bucket'     => $this->getPrivateBucketName(),
                'objectPath' => ltrim(substr($trimmed, strlen('supabase-private:')), '/'),
                'private'    => true,
            ];
        }
        if (str_starts_with($trimmed, 'supabase:')) {
            return [
                'bucket'     => $this->config->bucketName,
                'objectPath' => ltrim(substr($trimmed, strlen('supabase:')), '/'),
                'private'    => false,
            ];
        }

        return [
            'bucket'     => $this->config->bucketName,
            'objectPath' => ltrim(str_replace('\\', '/', $trimmed), '/'),
            'private'    => false,
        ];
    }

    public function extractObjectPath(string $storedPath): string
    {
        return $this->extractBucketAndObjectPath($storedPath)['objectPath'];
    }

    public function buildReference(string $objectPath, bool $private = false): string
    {
        $clean = ltrim(str_replace('\\', '/', $objectPath), '/');
        if ($private && $this->config->privateBucketName !== '') {
            return 'supabase-private:' . $clean;
        }

        return 'supabase:' . $clean;
    }

    /**
     * Resolves a local relative path strictly inside a base directory using realpath() boundary checks.
     * Returns null on any path traversal attempt or missing file.
     */
    public function resolveSafeLocalPath(string $baseDir, string $relativePath): ?string
    {
        $realBase = realpath($baseDir);
        if ($realBase === false || ! is_dir($realBase)) {
            return null;
        }

        $cleanRel = ltrim(str_replace(['\\', "\0"], ['/', ''], trim($relativePath)), '/');
        if ($cleanRel === '' || str_contains($cleanRel, '..')) {
            return null;
        }

        // Normalize legacy "uploads/..." prefix when baseDir already ends in "uploads"
        $baseTail = strtolower(basename($realBase));
        if ($baseTail === 'uploads' && str_starts_with(strtolower($cleanRel), 'uploads/')) {
            $cleanRel = substr($cleanRel, strlen('uploads/'));
        }

        $candidate = $realBase . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cleanRel);
        $realCandidate = realpath($candidate);
        if ($realCandidate === false || ! is_file($realCandidate)) {
            return null;
        }

        $normalizedBase = rtrim($realBase, '\\/') . DIRECTORY_SEPARATOR;
        if (DIRECTORY_SEPARATOR === '\\') {
            if (stripos($realCandidate, $normalizedBase) !== 0) {
                return null;
            }
        } elseif (! str_starts_with($realCandidate, $normalizedBase)) {
            return null;
        }

        return $realCandidate;
    }

    /**
     * Uploads an UploadedFile to Supabase Storage under the given object path
     * (e.g. "news/abc.jpg" or "profile_pictures/xyz.png").
     *
     * @param bool $private When true, targets the configured private bucket for sensitive documents.
     * @return string|null Returns "supabase:<objectPath>" or "supabase-private:<objectPath>" on success, or null on failure.
     */
    public function uploadUploadedFile(UploadedFile $file, string $objectPath, bool $upsert = false, bool $private = false): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $tempPath = $file->getTempName();
        if ($tempPath === '' || ! is_file($tempPath)) {
            return null;
        }

        $contents = @file_get_contents($tempPath);
        if ($contents === false) {
            return null;
        }

        $mimeType = (string) ($file->getMimeType() ?: 'application/octet-stream');

        return $this->uploadBinary($contents, $objectPath, $mimeType, $upsert, $private);
    }

    /**
     * Uploads raw binary content to Supabase Storage.
     *
     * @param bool $private When true, targets the configured private bucket for sensitive documents.
     * @return string|null Returns "supabase:<objectPath>" or "supabase-private:<objectPath>" on success, or null on failure.
     */
    public function uploadBinary(string $contents, string $objectPath, string $mimeType = 'application/octet-stream', bool $upsert = false, bool $private = false): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $cleanObjectPath = ltrim(str_replace('\\', '/', $objectPath), '/');
        $targetBucket = $private ? $this->getPrivateBucketName() : $this->config->bucketName;
        $uploadUrl = rtrim($this->config->projectUrl, '/')
            . '/storage/v1/object/'
            . rawurlencode($targetBucket)
            . '/'
            . $this->encodeObjectPath($cleanObjectPath);

        $curl = curl_init($uploadUrl);
        if ($curl === false) {
            return null;
        }

        curl_setopt_array($curl, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $this->buildAuthHeaders($mimeType, $upsert),
            CURLOPT_POSTFIELDS     => $contents,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $responseBody = curl_exec($curl);
        $curlError = curl_error($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($statusCode < 200 || $statusCode >= 300) {
            log_message('error', 'Supabase Storage upload failed ({status}) for {bucket}/{path}: {err} {body}', [
                'status' => $statusCode,
                'bucket' => $targetBucket,
                'path'   => $cleanObjectPath,
                'err'    => $curlError,
                'body'   => is_string($responseBody) ? $responseBody : '',
            ]);
            return null;
        }

        return $this->buildReference($cleanObjectPath, $private);
    }

    /**
     * Downloads an object directly from Supabase Storage using server-side authenticated headers
     * so sensitive files can be streamed through authorized PHP endpoints without public bucket exposure.
     *
     * @return array{body: string, contentType: string}|null
     */
    public function downloadObject(string $storedPath): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $resolved = $this->extractBucketAndObjectPath($storedPath);
        if ($resolved['objectPath'] === '') {
            return null;
        }

        $encodedBucket = rawurlencode($resolved['bucket']);
        $encodedPath = $this->encodeObjectPath($resolved['objectPath']);
        $endpoints = [
            rtrim($this->config->projectUrl, '/') . '/storage/v1/object/authenticated/' . $encodedBucket . '/' . $encodedPath,
            rtrim($this->config->projectUrl, '/') . '/storage/v1/object/' . $encodedBucket . '/' . $encodedPath,
        ];

        foreach ($endpoints as $downloadUrl) {
            $curl = curl_init($downloadUrl);
            if ($curl === false) {
                continue;
            }

            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER     => $this->buildAuthHeaders(),
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            $body = curl_exec($curl);
            $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $contentType = trim((string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
            curl_close($curl);

            if ($statusCode >= 200 && $statusCode < 300 && is_string($body) && $body !== '') {
                $cleanMime = trim(explode(';', $contentType)[0] ?? '');
                return [
                    'body'        => $body,
                    'contentType' => $cleanMime !== '' ? $cleanMime : 'application/octet-stream',
                ];
            }
        }

        return null;
    }

    /**
     * Generates a short-lived Supabase Storage signed URL for a private or authenticated object.
     */
    public function createSignedUrl(string $storedPath, int $expiresInSeconds = 120): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        $resolved = $this->extractBucketAndObjectPath($storedPath);
        if ($resolved['objectPath'] === '') {
            return null;
        }

        $ttl = max(30, min(900, $expiresInSeconds));
        $signUrl = rtrim($this->config->projectUrl, '/')
            . '/storage/v1/object/sign/'
            . rawurlencode($resolved['bucket'])
            . '/'
            . $this->encodeObjectPath($resolved['objectPath']);

        $curl = curl_init($signUrl);
        if ($curl === false) {
            return null;
        }

        curl_setopt_array($curl, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $this->buildAuthHeaders('application/json'),
            CURLOPT_POSTFIELDS     => json_encode(['expiresIn' => $ttl]),
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $responseBody = curl_exec($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        if ($statusCode < 200 || $statusCode >= 300 || ! is_string($responseBody)) {
            return null;
        }

        $decoded = json_decode($responseBody, true);
        if (! is_array($decoded)) {
            return null;
        }

        $signedPath = trim((string) ($decoded['signedURL'] ?? $decoded['signedUrl'] ?? ''));
        if ($signedPath === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $signedPath)) {
            return $signedPath;
        }

        if (str_starts_with($signedPath, '/storage/v1/')) {
            return rtrim($this->config->projectUrl, '/') . $signedPath;
        }

        return rtrim($this->config->projectUrl, '/') . '/storage/v1/' . ltrim($signedPath, '/');
    }

    /**
     * Deletes an object from Supabase Storage given a "supabase:<path>", "supabase-private:<path>", or raw object path.
     */
    public function deleteReference(?string $storedPath): void
    {
        if (! $this->isConfigured() || ! is_string($storedPath) || trim($storedPath) === '') {
            return;
        }

        $resolved = $this->extractBucketAndObjectPath($storedPath);
        if ($resolved['objectPath'] === '') {
            return;
        }

        $deleteUrl = rtrim($this->config->projectUrl, '/')
            . '/storage/v1/object/'
            . rawurlencode($resolved['bucket'])
            . '/'
            . $this->encodeObjectPath($resolved['objectPath']);

        $curl = curl_init($deleteUrl);
        if ($curl === false) {
            return;
        }

        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => 'DELETE',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $this->buildAuthHeaders(),
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        curl_exec($curl);
        curl_close($curl);
    }

    /**
     * Resolves a PUBLIC stored file path ("supabase:...", full URL, or local relative path) to a browser-loadable URL.
     * Never exposes private bucket references ("supabase-private:...").
     */
    public function resolvePublicUrl(?string $storedPath): ?string
    {
        if (! is_string($storedPath)) {
            return null;
        }

        $trimmed = trim($storedPath);
        if ($trimmed === '' || $this->isPrivateReference($trimmed)) {
            return null;
        }

        if (preg_match('#^https?://#i', $trimmed)) {
            return $trimmed;
        }

        if ($this->isSupabaseReference($trimmed)) {
            $objectPath = $this->extractObjectPath($trimmed);
            return rtrim($this->config->projectUrl, '/')
                . '/storage/v1/object/public/'
                . rawurlencode($this->config->bucketName)
                . '/'
                . $this->encodeObjectPath($objectPath);
        }

        return base_url(str_replace('\\', '/', $trimmed));
    }

    private function encodeObjectPath(string $path): string
    {
        if (str_contains($path, "\0")) {
            throw new \InvalidArgumentException('Invalid storage object path.');
        }

        $rawSegments = explode('/', str_replace('\\', '/', $path));
        $encoded = [];
        foreach ($rawSegments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new \InvalidArgumentException('Path traversal is not permitted in storage object path.');
            }
            $encoded[] = rawurlencode($segment);
        }

        return implode('/', $encoded);
    }
}
