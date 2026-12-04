<?php

namespace App\Services;

use CodeIgniter\HTTP\Files\UploadedFile;

class AlumniIdPhotoValidatorService
{
    private string $apiKey;
    private string $model;

    public function __construct()
    {
        $key = trim((string) (
            env('GEMINI_API_KEY')
            ?? env('GEMINI.API.KEY')
            ?? getenv('GEMINI_API_KEY')
            ?: ''
        ));

        // Direct .env fallback in case Apache/PHP-FPM did not reload newly added keys
        if ($key === '' && defined('ROOTPATH') && is_file(ROOTPATH . '.env')) {
            foreach ((array) @file(ROOTPATH . '.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $trimmed = trim((string) $line);
                if ($trimmed === '' || $trimmed[0] === '#' || strpos($trimmed, '=') === false) {
                    continue;
                }
                [$k, $v] = explode('=', $trimmed, 2);
                $k = trim($k);
                if ($k === 'GEMINI_API_KEY' || $k === 'GEMINI.API.KEY') {
                    $key = trim($v, " \t\r\n'\"");
                    break;
                }
            }
        }

        $this->apiKey = $key;
        $this->model  = trim((string) (
            env('GEMINI_MODEL')
            ?? env('GEMINI.MODEL')
            ?? getenv('GEMINI_MODEL')
            ?: 'gemini-3.5-flash-lite'
        ));
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Validate an uploaded Alumni ID photograph using local image dimension checks
     * followed by Google Gemini Vision (Free Tier) formal-ID compliance analysis.
     *
     * @return array{
     *   approved: bool,
     *   ai_checked: bool,
     *   message: string,
     *   issues: array<int, string>
     * }
     */
    public function validate(UploadedFile $file): array
    {
        $tempPath = $file->getTempName();
        if (! is_string($tempPath) || $tempPath === '' || ! is_file($tempPath)) {
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'Unable to read the uploaded image file.',
                'issues'     => ['Please select a valid JPG, PNG, or WEBP image file.'],
            ];
        }

        // 1. Fast local image dimension & aspect ratio checks (0 API cost)
        $imgInfo = @getimagesize($tempPath);
        if (! is_array($imgInfo) || empty($imgInfo[0]) || empty($imgInfo[1])) {
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'The selected file is not a valid image.',
                'issues'     => ['Please upload a clear JPG, PNG, or WEBP photograph.'],
            ];
        }

        $width  = (int) $imgInfo[0];
        $height = (int) $imgInfo[1];

        if ($width < 200 || $height < 200) {
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'Photo resolution is too low for an official Alumni ID.',
                'issues'     => ['Use a clearer photo with at least 200 × 200 pixels resolution.'],
            ];
        }

        $ratio = $width / max(1, $height);
        if ($ratio < 0.45 || $ratio > 2.2) {
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'Photo dimensions are not suitable for an ID card.',
                'issues'     => ['Please crop your photo to a standard portrait or square headshot.'],
            ];
        }

        // 2. If GEMINI_API_KEY is not configured yet, allow upload gracefully
        if (! $this->isConfigured()) {
            log_message('info', 'AlumniIdPhotoValidatorService: GEMINI_API_KEY not configured; skipping AI formal check.');
            return [
                'approved'   => true,
                'ai_checked' => false,
                'message'    => 'Photo passed basic checks.',
                'issues'     => [],
            ];
        }

        // 3. Call Google Gemini Vision API to verify formal Alumni ID compliance
        $rawBytes = @file_get_contents($tempPath);
        if (! is_string($rawBytes) || $rawBytes === '') {
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'Unable to read the uploaded image.',
                'issues'     => [],
            ];
        }

        $mimeType = (string) ($file->getMimeType() ?: 'image/jpeg');
        $base64   = base64_encode($rawBytes);

        $prompt = <<<'PROMPT'
You are a strict university Alumni ID photo reviewer for USTP (University of Science and Technology of Southern Philippines).
Inspect the uploaded image and decide whether it is suitable as a professional, formal Alumni ID photo (like a passport, 2x2 ID, or corporate headshot).

Check ALL criteria STRICTLY:
1. Single real human person: Must be a real photograph of ONE person only (reject cartoons, anime, avatars, pets, objects, memes, landscapes, screenshots, or group photos with multiple people).
2. Clear front-facing headshot: Face must be clearly visible, centered, facing directly forward, eyes open, no sunglasses, masks, hats, hands near face, peace signs, mirror selfies, tilted/candid poses, or filters/stickers.
3. Strict formal or business attire: Collared shirt, polo, blouse, dress shirt, blazer, suit, or academic/graduation attire ONLY. Reject casual t-shirts, hoodies, sleeveless/tank tops, jerseys, swimwear, or loungewear.
4. Clean, plain ID background & good lighting: Solid, studio, or very neat neutral background ONLY. Reject messy rooms, bedrooms, outdoor scenes, crowds, vehicles, dim/dark lighting, or blurry photos.

If ANY criterion fails, set approved to false.
Respond ONLY with valid JSON matching this exact schema:
{
  "approved": boolean,
  "reason": "One short friendly sentence explaining the decision.",
  "issues": ["Short actionable fix 1", "Short actionable fix 2"]
}
If approved is true, issues MUST be an empty array [].
If approved is false, provide 1 to 3 concise, polite, actionable items in issues.
PROMPT;

        $result = $this->callGemini($this->model, $mimeType, $base64, $prompt);

        // Fallback to gemini-2.5-flash-lite if primary model returns 404/unsupported
        if ($result === null && $this->model !== 'gemini-2.5-flash-lite') {
            $result = $this->callGemini('gemini-2.5-flash-lite', $mimeType, $base64, $prompt);
        }

        // Do not silently accept unverified photos when Gemini is configured
        if ($result === null) {
            log_message('error', 'AlumniIdPhotoValidatorService: Gemini API call failed for Alumni ID photo.');
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'Unable to verify your Alumni ID photo right now. Please try again in a moment.',
                'issues'     => ['Ensure your photo is a clear formal headshot (under 5 MB) and try uploading again.'],
            ];
        }

        $approved = (bool) ($result['approved'] ?? false);
        $reason   = trim((string) ($result['reason'] ?? ''));
        $issues   = [];
        if (isset($result['issues']) && is_array($result['issues'])) {
            foreach ($result['issues'] as $item) {
                $clean = trim((string) $item);
                if ($clean !== '') {
                    $issues[] = $clean;
                }
            }
        }

        if (! $approved) {
            return [
                'approved'   => false,
                'ai_checked' => true,
                'message'    => $reason !== '' ? $reason : 'This photo does not meet the formal Alumni ID requirements.',
                'issues'     => $issues !== [] ? array_slice($issues, 0, 3) : [
                    'Upload a clear, front-facing headshot in formal or smart-casual attire with a neat background.',
                ],
            ];
        }

        return [
            'approved'   => true,
            'ai_checked' => true,
            'message'    => $reason !== '' ? $reason : 'Photo approved for your Digital Alumni ID.',
            'issues'     => [],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function callGemini(string $model, string $mimeType, string $base64Image, string $prompt): ?array
    {
        if (! function_exists('curl_init')) {
            return null;
        }

        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
            rawurlencode($model),
            rawurlencode($this->apiKey)
        );

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt],
                        [
                            'inlineData' => [
                                'mimeType' => $mimeType,
                                'data'     => $base64Image,
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'temperature'      => 0.1,
                'responseMimeType' => 'application/json',
            ],
        ];

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT        => 20,
        ]);

        $responseBody = curl_exec($ch);
        $httpCode     = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr      = curl_error($ch);
        curl_close($ch);

        if ($responseBody === false || $httpCode < 200 || $httpCode >= 300) {
            log_message('error', 'AlumniIdPhotoValidatorService: Gemini HTTP {code} ({err})', [
                'code' => $httpCode,
                'err'  => $curlErr !== '' ? $curlErr : substr((string) $responseBody, 0, 300),
            ]);
            return null;
        }

        $decoded = json_decode((string) $responseBody, true);
        if (! is_array($decoded)) {
            return null;
        }

        $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
        $text = '';
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (! is_array($part) || ! empty($part['thought'])) {
                    continue;
                }
                if (isset($part['text']) && is_string($part['text']) && trim($part['text']) !== '') {
                    $text = trim($part['text']);
                    break;
                }
            }
        }
        if ($text === '') {
            return null;
        }

        // Strip markdown fences if returned despite responseMimeType
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $text) ?? $text;
        }

        $parsed = json_decode(trim($text), true);
        return is_array($parsed) && array_key_exists('approved', $parsed) ? $parsed : null;
    }
}
