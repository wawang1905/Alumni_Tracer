<?php

namespace App\Services;

use CodeIgniter\HTTP\Files\UploadedFile;

class AlumniIdPhotoValidatorService
{
    private string $apiKey;
    private string $model;

    public function __construct()
    {
        $this->apiKey = trim((string) (
            env('GEMINI_API_KEY')
            ?? env('GEMINI.API.KEY')
            ?? getenv('GEMINI_API_KEY')
            ?: ''
        ));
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
You are a strict yet fair university Alumni ID photo reviewer for USTP (University of Science and Technology of Southern Philippines).
Inspect the uploaded image and decide whether it is suitable as a professional, formal Alumni ID photo.

Check these criteria:
1. Single real human person: Must be a real photograph of ONE person (reject cartoons, anime, avatars, pets, objects, memes, landscapes, or group photos with multiple people).
2. Clear front-facing headshot: Face must be clearly visible, facing forward, eyes open, not covered by sunglasses, face masks, hands, or heavy novelty filters/stickers.
3. Appropriate formal or smart-casual attire: Collared shirt, polo, blouse, dress shirt, blazer, suit, or neat graduation/professional attire is acceptable. Reject sleeveless/tank tops, swimwear, shirtless photos, or overly casual/inappropriate clothing.
4. Acceptable photo quality & background: Good lighting, reasonably sharp (not heavily blurred), and a reasonably neat/uncluttered background (plain wall, studio, or clean neutral backdrop preferred).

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

        // If Gemini API is temporarily unreachable / rate-limited, fail-open so alumni are not blocked
        if ($result === null) {
            log_message('warning', 'AlumniIdPhotoValidatorService: Gemini API unavailable; falling back to basic validation.');
            return [
                'approved'   => true,
                'ai_checked' => false,
                'message'    => 'Photo passed basic checks.',
                'issues'     => [],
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
            log_message('warning', 'AlumniIdPhotoValidatorService: Gemini HTTP {code} ({err})', [
                'code' => $httpCode,
                'err'  => $curlErr !== '' ? $curlErr : substr((string) $responseBody, 0, 240),
            ]);
            return null;
        }

        $decoded = json_decode((string) $responseBody, true);
        if (! is_array($decoded)) {
            return null;
        }

        $text = (string) ($decoded['candidates'][0]['content']['parts'][0]['text'] ?? '');
        $text = trim($text);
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
