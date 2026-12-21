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
            ?: 'gemini-2.5-flash-lite'
        ));
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Validate an uploaded Alumni ID photograph using local image dimension checks
     * followed by Google Gemini Vision (Free Tier) formal-ID compliance analysis
     * and face bounding-box detection for automatic portrait centering.
     *
     * @return array{
     *   approved: bool,
     *   ai_checked: bool,
     *   message: string,
     *   issues: array<int, string>,
     *   face_box?: array{0: int, 1: int, 2: int, 3: int}|null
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

        if ($width > 6000 || $height > 6000 || ($width * $height) > 25000000) {
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'Photo dimensions exceed the maximum supported resolution.',
                'issues'     => ['Please resize your photograph to 6000 × 6000 pixels or smaller (max 25 MP) before uploading.'],
            ];
        }

        $ratio = $width / max(1, $height);
        if ($ratio < 0.35 || $ratio > 2.4) {
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'Photo dimensions are not suitable for an ID card.',
                'issues'     => ['Please upload a standard portrait or square formal photograph.'],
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
                'face_box'   => null,
            ];
        }

        // 3. Prepare EXIF-normalized image bytes so Gemini Vision's face_box aligns with GD cropping
        $mimeType = (string) ($file->getMimeType() ?: 'image/jpeg');
        $normalized = $this->getExifNormalizedBytes($tempPath, $mimeType);
        if ($normalized !== null) {
            $rawBytes = $normalized['bytes'];
            $mimeType = $normalized['mime'];
        } else {
            $rawBytes = @file_get_contents($tempPath);
        }

        if (! is_string($rawBytes) || $rawBytes === '') {
            return [
                'approved'   => false,
                'ai_checked' => false,
                'message'    => 'Unable to read the uploaded image.',
                'issues'     => [],
            ];
        }

        $base64 = base64_encode($rawBytes);

        $prompt = <<<'PROMPT'
You are a strict university Alumni ID photo reviewer for USTP (University of Science and Technology of Southern Philippines).
Inspect the uploaded image and decide whether it is suitable as a professional, formal Alumni ID photo (like a passport, 2x2 ID, or corporate headshot).

Check ALL criteria STRICTLY:
1. Single real human person: Must be a real photograph of ONE person only (reject cartoons, anime, avatars, pets, objects, memes, landscapes, screenshots, or group photos with multiple people).
2. Clear front-facing portrait: Face must be clearly visible, facing directly forward, eyes open, no sunglasses, masks, hats, hands near face, peace signs, mirror selfies, tilted/candid poses, or filters/stickers. Note: A slightly longer/taller formal portrait (e.g., half-body) or slightly off-center framing is ACCEPTABLE because our system will automatically detect and center the person's face.
3. Strict formal or business attire: Collared shirt, polo, blouse, dress shirt, blazer, suit, or academic/graduation attire ONLY. Reject casual t-shirts, hoodies, sleeveless/tank tops, jerseys, swimwear, or loungewear.
4. Clean, plain ID background & good lighting: Solid, studio, or very neat neutral background ONLY. Reject messy rooms, bedrooms, outdoor scenes, crowds, vehicles, dim/dark lighting, or blurry photos.

Also detect the exact bounding box of the person's HEAD AND FACE (from the very top of the hair/head down to the bottom of the chin, and left ear/cheek to right ear/cheek) as normalized integers from 0 to 1000 in [ymin, xmin, ymax, xmax] order.

If ANY criterion fails, set approved to false.
Respond ONLY with valid JSON matching this exact schema:
{
  "approved": boolean,
  "reason": "One short friendly sentence explaining the decision.",
  "issues": ["Short actionable fix 1", "Short actionable fix 2"],
  "face_box": [ymin, xmin, ymax, xmax]
}
If approved is true, issues MUST be an empty array [].
If approved is false, provide 1 to 3 concise, polite, actionable items in issues.
If no human face is visible, set face_box to null.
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

        $faceBox = $this->sanitizeFaceBox($result['face_box'] ?? null);

        if (! $approved) {
            return [
                'approved'   => false,
                'ai_checked' => true,
                'message'    => $reason !== '' ? $reason : 'This photo does not meet the formal Alumni ID requirements.',
                'issues'     => $issues !== [] ? array_slice($issues, 0, 3) : [
                    'Upload a clear, front-facing headshot in formal or smart-casual attire with a neat background.',
                ],
                'face_box'   => $faceBox,
            ];
        }

        return [
            'approved'   => true,
            'ai_checked' => true,
            'message'    => $reason !== '' ? $reason : 'Photo approved for your Digital Alumni ID.',
            'issues'     => [],
            'face_box'   => $faceBox,
        ];
    }

    /**
     * Automatically detect the person's face (using Gemini's face_box when available,
     * falling back to local GD skin-tone + foreground portrait detection) and crop/center
     * the image into a crisp formal ID portrait matching the Alumni ID frame (480:500 ratio).
     *
     * @param array{0: int, 1: int, 2: int, 3: int}|null $faceBox Normalized [ymin, xmin, ymax, xmax] (0..1000)
     * @return array{bytes: string, mime: string, ext: string, size: int, face_detected: bool}|null
     */
    public function autoCenterIdPhoto(
        UploadedFile $file,
        ?array $faceBox = null,
        int $targetW = 600,
        int $targetH = 625
    ): ?array {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $tempPath = $file->getTempName();
        if (! is_string($tempPath) || $tempPath === '' || ! is_file($tempPath)) {
            return null;
        }

        $mimeType = (string) ($file->getMimeType() ?: 'image/jpeg');
        $src = $this->loadExifNormalizedGdImage($tempPath, $mimeType);
        if (! $src) {
            return null;
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW < 50 || $srcH < 50) {
            imagedestroy($src);
            return null;
        }

        $facePx = null;
        $faceDetected = false;

        // 1. Primary: use Gemini Vision's normalized [ymin, xmin, ymax, xmax] (0..1000)
        if (is_array($faceBox) && count($faceBox) === 4) {
            $ymin = ($faceBox[0] / 1000.0) * $srcH;
            $xmin = ($faceBox[1] / 1000.0) * $srcW;
            $ymax = ($faceBox[2] / 1000.0) * $srcH;
            $xmax = ($faceBox[3] / 1000.0) * $srcW;
            if (($ymax - $ymin) >= $srcH * 0.06 && ($xmax - $xmin) >= $srcW * 0.06) {
                $facePx = [$ymin, $xmin, $ymax, $xmax];
                $faceDetected = true;
            }
        }

        // 2. Fallback: local GD portrait/face detector (skin-tone + foreground silhouette)
        if ($facePx === null) {
            $facePx = $this->detectPortraitFaceBox($src, $srcW, $srcH);
            if ($facePx !== null) {
                $faceDetected = true;
            }
        }

        $targetRatio = $targetW / max(1, $targetH); // 0.96 (matches 480x500 ID frame)

        // Maximum crop rectangle that fits inside the source image at targetRatio
        if (($srcW / $srcH) > $targetRatio) {
            $maxCropH = (float) $srcH;
            $maxCropW = $maxCropH * $targetRatio;
        } else {
            $maxCropW = (float) $srcW;
            $maxCropH = $maxCropW / $targetRatio;
        }

        if ($facePx !== null) {
            [$ymin, $xmin, $ymax, $xmax] = $facePx;
            $faceH = max(1.0, $ymax - $ymin);
            $faceW = max(1.0, $xmax - $xmin);
            $faceCenterX = ($xmin + $xmax) / 2.0;
            $faceCenterY = ($ymin + $ymax) / 2.0;

            // Standard passport / formal ID framing:
            // Face/head height ~46% of ID frame height -> leaves ~14-18% headroom and ~36% neck/shoulders.
            $idealCropH = max($faceH / 0.46, ($faceW / 0.42) / $targetRatio);

            // Clamp so we never zoom in too tightly or exceed the source image dimensions
            $minCropH = min($maxCropH, max($faceH * 1.65, 220.0));
            $cropH = max($minCropH, min($maxCropH, $idealCropH));
            $cropW = $cropH * $targetRatio;
            if ($cropW > $srcW) {
                $cropW = (float) $srcW;
                $cropH = $cropW / $targetRatio;
            }

            // Center horizontally on the detected face
            $srcX = $faceCenterX - ($cropW / 2.0);
            $srcX = max(0.0, min($srcW - $cropW, $srcX));

            // Center vertically with portrait sweet spot: face center at 40% from top,
            // while preserving ~12% headroom above top of hair/head whenever available.
            $idealSrcY = $faceCenterY - ($cropH * 0.40);
            $headroomSrcY = $ymin - ($cropH * 0.13);
            $srcY = min($idealSrcY, $headroomSrcY);
            $srcY = max(0.0, min($srcH - $cropH, $srcY));
        } else {
            // Safe portrait fallback if no face box could be determined
            $cropW = $maxCropW;
            $cropH = $maxCropH;
            $srcX = ($srcW - $cropW) / 2.0;
            $srcY = ($srcH > $cropH) ? min(($srcH - $cropH) * 0.18, $srcH - $cropH) : 0.0;
        }

        $dst = imagecreatetruecolor($targetW, $targetH);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefill($dst, 0, 0, $white);
        imagecopyresampled(
            $dst,
            $src,
            0,
            0,
            (int) round($srcX),
            (int) round($srcY),
            $targetW,
            $targetH,
            max(1, (int) round($cropW)),
            max(1, (int) round($cropH))
        );

        ob_start();
        imagejpeg($dst, null, 92);
        $jpegBytes = ob_get_clean();

        imagedestroy($src);
        imagedestroy($dst);

        if (! is_string($jpegBytes) || $jpegBytes === '') {
            return null;
        }

        return [
            'bytes'         => $jpegBytes,
            'mime'          => 'image/jpeg',
            'ext'           => 'jpg',
            'size'          => strlen($jpegBytes),
            'face_detected' => $faceDetected,
        ];
    }

    /**
     * Validate and clamp Gemini's normalized [ymin, xmin, ymax, xmax] (0..1000) face box.
     *
     * @param mixed $raw
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    private function sanitizeFaceBox($raw): ?array
    {
        if (! is_array($raw) || count($raw) !== 4) {
            return null;
        }
        $vals = [];
        foreach ($raw as $v) {
            if (! is_numeric($v)) {
                return null;
            }
            $vals[] = max(0, min(1000, (int) round((float) $v)));
        }
        [$ymin, $xmin, $ymax, $xmax] = $vals;
        if ($ymax <= $ymin + 30 || $xmax <= $xmin + 30) {
            return null;
        }
        return [$ymin, $xmin, $ymax, $xmax];
    }

    /**
     * Load an uploaded image into a GD resource with EXIF orientation applied.
     *
     * @return \GdImage|resource|null
     */
    private function loadExifNormalizedGdImage(string $tempPath, string $mimeType)
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }
        $raw = @file_get_contents($tempPath);
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        $img = @imagecreatefromstring($raw);
        if (! $img) {
            return null;
        }

        if (stripos($mimeType, 'jpeg') !== false && function_exists('exif_read_data') && function_exists('imagerotate')) {
            $exif = @exif_read_data($tempPath);
            $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
            $angle = match ($orientation) {
                3 => 180,
                6 => -90,
                8 => 90,
                default => 0,
            };
            if ($angle !== 0) {
                $rotated = @imagerotate($img, $angle, 0);
                if ($rotated) {
                    imagedestroy($img);
                    $img = $rotated;
                }
            }
        }

        return $img;
    }

    /**
     * Return EXIF-normalized JPEG bytes only when EXIF rotation is actually needed.
     *
     * @return array{bytes: string, mime: string}|null
     */
    private function getExifNormalizedBytes(string $tempPath, string $mimeType): ?array
    {
        if (stripos($mimeType, 'jpeg') === false || ! function_exists('exif_read_data')) {
            return null;
        }
        $exif = @exif_read_data($tempPath);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        if (! in_array($orientation, [3, 6, 8], true)) {
            return null;
        }

        $img = $this->loadExifNormalizedGdImage($tempPath, $mimeType);
        if (! $img) {
            return null;
        }
        ob_start();
        imagejpeg($img, null, 92);
        $bytes = ob_get_clean();
        imagedestroy($img);

        if (! is_string($bytes) || $bytes === '') {
            return null;
        }
        return ['bytes' => $bytes, 'mime' => 'image/jpeg'];
    }

    /**
     * Local fallback portrait face detector using YCbCr skin-tone clustering + border-background
     * foreground silhouette analysis so centering still works when Gemini API is unavailable.
     *
     * @param \GdImage|resource $src
     * @return array{0: float, 1: float, 2: float, 3: float}|null [ymin, xmin, ymax, xmax] in source pixels
     */
    private function detectPortraitFaceBox($src, int $srcW, int $srcH): ?array
    {
        $scale = min(1.0, 120.0 / max($srcW, $srcH));
        $w = max(24, (int) round($srcW * $scale));
        $h = max(24, (int) round($srcH * $scale));

        $small = imagecreatetruecolor($w, $h);
        imagecopyresampled($small, $src, 0, 0, 0, 0, $w, $h, $srcW, $srcH);

        // Estimate background RGB from top-left and top-right corners
        $bgSamples = [];
        for ($y = 0; $y < max(3, (int) ($h * 0.12)); $y++) {
            foreach ([0, 1, 2, $w - 3, $w - 2, $w - 1] as $x) {
                $rgb = imagecolorat($small, max(0, min($w - 1, $x)), $y);
                $bgSamples[] = [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
            }
        }
        $bgR = $bgG = $bgB = 240.0;
        if ($bgSamples !== []) {
            $bgR = array_sum(array_column($bgSamples, 0)) / count($bgSamples);
            $bgG = array_sum(array_column($bgSamples, 1)) / count($bgSamples);
            $bgB = array_sum(array_column($bgSamples, 2)) / count($bgSamples);
        }

        // Scan upper 72% of image for skin-tone face pixels & foreground silhouette
        $maxScanY = (int) round($h * 0.72);
        $skinXs = [];
        $skinYs = [];
        $fgTopY = $h;
        $fgXs = [];

        for ($y = 0; $y < $maxScanY; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                $bgDist = abs($r - $bgR) + abs($g - $bgG) + abs($b - $bgB);
                if ($bgDist > 55) {
                    if ($y < $fgTopY) {
                        $fgTopY = $y;
                    }
                    $fgXs[] = $x;
                }

                // Standard YCbCr skin-tone cluster (works across diverse skin tones)
                $cb = 128.0 - 0.168736 * $r - 0.331264 * $g + 0.5 * $b;
                $cr = 128.0 + 0.5 * $r - 0.418688 * $g - 0.081312 * $b;
                if ($cb >= 77 && $cb <= 127 && $cr >= 133 && $cr <= 173 && $r > 45 && $bgDist > 35) {
                    $skinXs[] = $x;
                    $skinYs[] = $y;
                }
            }
        }

        imagedestroy($small);

        // Prefer skin-tone cluster if enough skin pixels were found
        if (count($skinXs) >= max(20, (int) ($w * $h * 0.012))) {
            sort($skinXs);
            sort($skinYs);
            $n = count($skinXs);
            $xminS = $skinXs[(int) floor($n * 0.10)];
            $xmaxS = $skinXs[(int) floor($n * 0.90)];
            $yminS = $skinYs[(int) floor($n * 0.08)];
            $ymaxS = $skinYs[(int) floor($n * 0.88)];

            // Expand slightly upward to include hair/top of head
            $faceHeightS = max(8.0, $ymaxS - $yminS);
            $headTopS = max(0.0, min($yminS - $faceHeightS * 0.32, (float) $fgTopY));

            return [
                $headTopS / $scale,
                $xminS / $scale,
                $ymaxS / $scale,
                $xmaxS / $scale,
            ];
        }

        // Secondary fallback: use foreground silhouette top + horizontal center
        if (count($fgXs) >= max(30, (int) ($w * $h * 0.03)) && $fgTopY < $h * 0.65) {
            sort($fgXs);
            $n = count($fgXs);
            $cx = $fgXs[(int) floor($n * 0.50)];
            $estHeadH = max(12.0, min($h * 0.36, ($h - $fgTopY) * 0.40));
            $estHeadW = $estHeadH * 0.78;
            return [
                $fgTopY / $scale,
                max(0.0, ($cx - $estHeadW / 2.0) / $scale),
                min((float) $srcH, ($fgTopY + $estHeadH) / $scale),
                min((float) $srcW, ($cx + $estHeadW / 2.0) / $scale),
            ];
        }

        return null;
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
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
            rawurlencode($model)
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
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $this->apiKey,
            ],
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
