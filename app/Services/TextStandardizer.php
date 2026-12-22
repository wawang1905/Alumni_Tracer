<?php

namespace App\Services;

/**
 * Centralized system-wide text capitalization and data standardization service.
 *
 * Rules enforced across all roles, APIs, forms, and CSV/Excel imports:
 * - Alumni Surnames: FULL UPPERCASE (preserving spaces, hyphens, apostrophes, accents)
 * - Person Names: Title Case (First Name, Middle Name, Staff Last Name, Emergency Contact, Payer Name)
 * - Institutional / Location / Employment / Title Fields: Title Case (preserving valid acronyms)
 * - Abbreviations / Codes: FULL UPPERCASE (Campus, College, Department abbreviations)
 * - Long Descriptions / Content / Notes: Sentence Case (preserving writing style, proper nouns, URLs)
 * - Preserved Untouched: Emails, Passwords, Tokens, IDs, Reference Numbers, URLs, File Paths
 */
class TextStandardizer
{
    /**
     * Common institutional, academic, and workplace acronyms preserved in Title Case
     * even when an entire input string is typed in ALL CAPS.
     *
     * @var array<string, true>
     */
    private const KNOWN_ACRONYMS = [
        'USTP'  => true,
        'BS'    => true,
        'BA'    => true,
        'MS'    => true,
        'MA'    => true,
        'IT'    => true,
        'CS'    => true,
        'HR'    => true,
        'CEO'   => true,
        'CFO'   => true,
        'CTO'   => true,
        'COO'   => true,
        'VP'    => true,
        'COE'   => true,
        'CSM'   => true,
        'CITC'  => true,
        'CEA'   => true,
        'COT'   => true,
        'CSTE'  => true,
        'COA'   => true,
        'CET'   => true,
        'BSIT'  => true,
        'BSCS'  => true,
        'BSIS'  => true,
        'BSCE'  => true,
        'BSEE'  => true,
        'BSME'  => true,
        'BSA'   => true,
        'BSED'  => true,
        'BEED'  => true,
        'BSBA'  => true,
        'BSHM'  => true,
        'BSTM'  => true,
        'BSAE'  => true,
        'PH'    => true,
        'ID'    => true,
        'AI'    => true,
        'UI'    => true,
        'UX'    => true,
        'QA'    => true,
        'API'   => true,
        'LGU'   => true,
        'BPO'   => true,
        'CHED'  => true,
        'DOST'  => true,
        'DICT'  => true,
        'DEPED' => true,
        'DPWH'  => true,
        'DOH'   => true,
        'PNP'   => true,
        'AFP'   => true,
        'HRIS'  => true,
        'RA'    => true,
        'II'    => true,
        'III'   => true,
        'IV'    => true,
    ];

    /**
     * Connector words (prepositions, articles, conjunctions, and Philippine/Spanish
     * place particles) kept lowercase in the middle of institutional/location titles.
     * Always capitalized when first word, last word, or immediately after a colon.
     *
     * @var array<string, true>
     */
    private const LOWERCASE_CONNECTORS = [
        'of'   => true,
        'in'   => true,
        'and'  => true,
        'for'  => true,
        'to'   => true,
        'at'   => true,
        'by'   => true,
        'on'   => true,
        'the'  => true,
        'a'    => true,
        'an'   => true,
        'or'   => true,
        'as'   => true,
        'with' => true,
        'from' => true,
        'into' => true,
        'per'  => true,
        'via'  => true,
        'de'   => true,
        'del'  => true,
        'la'   => true,
        'las'  => true,
        'los'  => true,
        'ng'   => true,
        'sa'   => true,
    ];

    /**
     * Collapse consecutive whitespace into a single space and trim ends.
     */
    public static function collapseSpaces(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        $clean = preg_replace('/\s+/u', ' ', trim($value));

        return $clean ?? trim($value);
    }

    /**
     * MANDATORY RULE: All alumni surnames must ALWAYS be stored and displayed in FULL UPPERCASE.
     * Preserves spaces, hyphens, apostrophes, periods, and accented UTF-8 characters.
     */
    public static function toAlumniSurname(?string $value): string
    {
        $clean = self::collapseSpaces($value);
        if ($clean === '') {
            return '';
        }

        return mb_strtoupper($clean, 'UTF-8');
    }

    /**
     * Uppercase institutional codes & abbreviations (e.g. USTP, COE, BSIT).
     */
    public static function toUppercaseCode(?string $value): string
    {
        $clean = self::collapseSpaces($value);
        if ($clean === '') {
            return '';
        }

        return mb_strtoupper($clean, 'UTF-8');
    }

    /**
     * Person name Title Case (First Name, Middle Name, Staff Last Name, Emergency Contact, Payer Name).
     * Always capitalizes the first letter of each word/hyphenated/apostrophe segment and lowercases the rest.
     */
    public static function toPersonTitleCase(?string $value): string
    {
        $clean = self::collapseSpaces($value);
        if ($clean === '') {
            return '';
        }

        return self::formatTitleTokens($clean, false, false);
    }

    /**
     * General Title Case for institutional, academic, location, company, job position, and title fields.
     * Capitalizes content words, keeps minor connector words lowercase in the middle of titles,
     * and preserves valid short uppercase acronyms.
     */
    public static function toTitleCase(?string $value, bool $preserveAcronyms = true): string
    {
        $clean = self::collapseSpaces($value);
        if ($clean === '') {
            return '';
        }

        return self::formatTitleTokens($clean, $preserveAcronyms, true);
    }

    /**
     * Sentence Case for longer descriptive fields (event details, news content, survey descriptions, notes).
     * Preserves multi-line structure, proper nouns, acronyms, URLs, and intentional writing style;
     * ensures the opening letter and lowercase sentence starts are capitalized.
     */
    public static function toSentenceCase(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        // Normalize CRLF -> LF, trim outer whitespace, collapse duplicate horizontal spaces per line
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($value));
        if ($normalized === '') {
            return '';
        }

        $lines = explode("\n", $normalized);
        $lines = array_map(static function (string $line): string {
            $trimmed = trim($line);
            if ($trimmed === '') {
                return '';
            }
            $collapsed = preg_replace('/[ \t]+/u', ' ', $trimmed) ?? $trimmed;
            // Do not touch lines beginning with a URL or email address
            if (preg_match('/^(https?:\/\/|www\.|[^\s@]+@[^\s@]+\.[^\s@]+)/i', $collapsed)) {
                return $collapsed;
            }

            // Capitalize first alphabetic character at start of line (skipping leading quotes/bullets/punctuation)
            $collapsed = preg_replace_callback(
                '/^([^[:alnum:]]*)(\p{Ll})/u',
                static fn (array $m): string => $m[1] . mb_strtoupper($m[2], 'UTF-8'),
                $collapsed
            ) ?? $collapsed;

            // Capitalize lowercase letter starting a new sentence after . ! ? followed by space(s)
            $collapsed = preg_replace_callback(
                '/([.!?]\s+)(["\'\(\[]*)(\p{Ll})/u',
                static fn (array $m): string => $m[1] . $m[2] . mb_strtoupper($m[3], 'UTF-8'),
                $collapsed
            ) ?? $collapsed;

            return $collapsed;
        }, $lines);

        return implode("\n", $lines);
    }

    /**
     * Standardize optional name suffixes (Jr., Sr., II, III, IV, V, VI, PhD, MD, etc.).
     */
    public static function formatSuffix(?string $value): ?string
    {
        $clean = self::collapseSpaces($value);
        if ($clean === '' || strcasecmp($clean, 'none') === 0) {
            return null;
        }

        $known = [
            'jr'    => 'Jr.',
            'jr.'   => 'Jr.',
            'sr'    => 'Sr.',
            'sr.'   => 'Sr.',
            'ii'    => 'II',
            'iii'   => 'III',
            'iv'    => 'IV',
            'v'     => 'V',
            'vi'    => 'VI',
            'vii'   => 'VII',
            'phd'   => 'PhD',
            'ph.d.' => 'Ph.D.',
            'md'    => 'MD',
            'm.d.'  => 'M.D.',
            'cpa'   => 'CPA',
            'lpt'   => 'LPT',
            'rn'    => 'RN',
            'rce'   => 'RCE',
            'ree'   => 'REE',
            'rme'   => 'RME',
            'engr'  => 'Engr.',
            'engr.' => 'Engr.',
            'atty'  => 'Atty.',
            'atty.' => 'Atty.',
            'dr'    => 'Dr.',
            'dr.'   => 'Dr.',
        ];

        $lower = strtolower($clean);
        if (isset($known[$lower])) {
            return $known[$lower];
        }

        return self::toTitleCase($clean, true);
    }

    /**
     * Format open-text survey responses according to the question's semantic intent.
     * - Preserves emails, URLs, pure numeric values, and dates untouched.
     * - Applies Title Case to employment/organization/location/name fields (e.g. Company Name, Job Position).
     * - Applies Sentence Case to free-form comments, feedback, or narrative answers.
     */
    public static function formatSurveyAnswerText(?string $answerText, ?string $questionText = null, ?string $analyticsKey = null): string
    {
        if ($answerText === null) {
            return '';
        }

        $trimmed = trim($answerText);
        if ($trimmed === '') {
            return '';
        }

        // Strictly preserve emails, URLs, reference-like tokens, and numeric/currency/date strings
        if (
            filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false
            || preg_match('/^(https?:\/\/|www\.)/i', $trimmed)
            || preg_match('/^[\d\s\.,\-\+\/\$₱%:]+$/u', $trimmed)
        ) {
            return $trimmed;
        }

        $key = strtolower(trim((string) ($analyticsKey ?? '')));
        $qText = strtolower(trim((string) ($questionText ?? '')));
        $combined = trim($key . ' ' . $qText);

        // Preserve explicitly case-sensitive / identifier questions
        if (preg_match('/\b(email|e-mail|website|url|link|password|reference|ref\s*no|id\s*number|student\s*id|alumni\s*id|license\s*no|tin|sss|philhealth|pag-ibig|contact\s*number|phone|mobile)\b/i', $combined)) {
            return $trimmed;
        }

        // Surname question -> FULL UPPERCASE
        if (preg_match('/\b(last\s*name|surname|family\s*name)\b/i', $combined)) {
            return self::toAlumniSurname($trimmed);
        }

        // Employment, company, job title, location, institution, or name fields -> Title Case
        $titleKeys = [
            'company_name', 'employer', 'employer_name', 'workplace', 'organization',
            'job_title', 'job_position', 'position', 'occupation', 'designation',
            'industry', 'industry_sector', 'sector', 'city', 'municipality',
            'province', 'barangay', 'country', 'work_location', 'location',
            'first_name', 'middle_name', 'full_name', 'course', 'program', 'college', 'department',
        ];
        if (
            ($key !== '' && in_array($key, $titleKeys, true))
            || preg_match('/\b(company|employer|organization|workplace|office|agency|business|job\s*title|job\s*position|position|occupation|designation|industry|sector|municipality|city|province|barangay|country|location|address|institution|school|university|degree|program|course|first\s*name|middle\s*name|full\s*name)\b/i', $combined)
        ) {
            // Only apply Title Case to concise single-line answers (<= 140 chars); longer answers get Sentence Case
            if (! str_contains($trimmed, "\n") && mb_strlen($trimmed, 'UTF-8') <= 140) {
                return self::toTitleCase($trimmed, true);
            }
        }

        return self::toSentenceCase($trimmed);
    }

    /**
     * Format a single-line string into Title Case, honoring hyphens, slashes, parentheses,
     * apostrophes, and optional lowercase connector words.
     */
    private static function formatTitleTokens(string $clean, bool $preserveAcronyms, bool $lowercaseConnectors = false): string
    {
        $hasLowercase = (bool) preg_match('/\p{Ll}/u', $clean);
        $words = explode(' ', $clean);
        $lastIdx = count($words) - 1;
        $formatted = [];

        foreach ($words as $idx => $word) {
            if ($word === '') {
                $formatted[] = '';
                continue;
            }

            // Preserve URLs or emails embedded inside a title untouched
            if (preg_match('/^(https?:\/\/|www\.|[^\s@]+@[^\s@]+\.[^\s@]+)/i', $word)) {
                $formatted[] = $word;
                continue;
            }

            $prevWord = $idx > 0 ? $words[$idx - 1] : '';
            $afterColonOrDash = $prevWord !== '' && (bool) preg_match('/[:—–-]$/u', $prevWord);
            $allowLowercaseConnector = $lowercaseConnectors
                && $idx > 0
                && $idx < $lastIdx
                && ! $afterColonOrDash;

            // Split by hyphen, slash, opening parenthesis/bracket while keeping delimiters
            $parts = preg_split('/([-\/\(\[])/u', $word, -1, PREG_SPLIT_DELIM_CAPTURE);
            if (! is_array($parts)) {
                $formatted[] = self::formatSingleSegment($word, $preserveAcronyms, $hasLowercase, $allowLowercaseConnector);
                continue;
            }

            $isCompound = count($parts) > 1;
            $out = '';
            foreach ($parts as $part) {
                if ($part === '' || $part === '-' || $part === '/' || $part === '(' || $part === '[') {
                    $out .= $part;
                    continue;
                }
                // Do not lowercase parts inside hyphenated/slashed/parenthesized tokens
                $out .= self::formatSingleSegment($part, $preserveAcronyms, $hasLowercase, $allowLowercaseConnector && ! $isCompound);
            }

            $formatted[] = $out;
        }

        return implode(' ', $formatted);
    }

    private static function formatSingleSegment(
        string $segment,
        bool $preserveAcronyms,
        bool $inputHasLowercase,
        bool $allowLowercaseConnector = false
    ): string {
        // Strip trailing punctuation for acronym/connector inspection
        if (! preg_match('/^([^[:alnum:]]*)(.*?)([^[:alnum:]]*)$/u', $segment, $m)) {
            return $segment;
        }
        $lead = $m[1];
        $core = $m[2];
        $trail = $m[3];

        if ($core === '') {
            return $segment;
        }

        if ($preserveAcronyms) {
            $upperCore = strtoupper($core);
            // If explicitly typed all-caps in a mixed-case string (2..6 ASCII letters), keep acronym (e.g. USTP, BS, BSIT, COE, HR, OR)
            if ($inputHasLowercase && preg_match('/^[A-Z]{2,6}$/', $core)) {
                return $lead . $core . $trail;
            }
            // Even in an ALL-CAPS string, preserve well-known institutional/degree/tech acronyms
            if (isset(self::KNOWN_ACRONYMS[$upperCore]) && preg_match('/^[A-Za-z]{2,6}$/', $core)) {
                if ($core === $upperCore) {
                    return $lead . $upperCore . $trail;
                }
            }
        }

        $lower = mb_strtolower($core, 'UTF-8');
        if ($allowLowercaseConnector && $lead === '' && isset(self::LOWERCASE_CONNECTORS[$lower])) {
            return $lower . $trail;
        }

        // Handle apostrophes inside names/words (e.g. O'Brien -> O'Brien, Dean's -> Dean's, L'Oreal -> L'Oreal)
        if (str_contains($core, "'")) {
            $aposParts = explode("'", $core);
            $rebuilt = [];
            foreach ($aposParts as $idx => $ap) {
                if ($ap === '') {
                    $rebuilt[] = '';
                    continue;
                }
                $apLower = mb_strtolower($ap, 'UTF-8');
                // Keep possessive/contraction suffixes lowercase after apostrophe ('s, 't, 're, 've, 'll, 'd, 'm)
                if ($idx > 0 && in_array($apLower, ['s', 't', 're', 've', 'll', 'd', 'm'], true)) {
                    $rebuilt[] = $apLower;
                } else {
                    $rebuilt[] = mb_strtoupper(mb_substr($apLower, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($apLower, 1, null, 'UTF-8');
                }
            }

            return $lead . implode("'", $rebuilt) . $trail;
        }

        $first = mb_strtoupper(mb_substr($lower, 0, 1, 'UTF-8'), 'UTF-8');
        $rest = mb_substr($lower, 1, null, 'UTF-8');

        return $lead . $first . $rest . $trail;
    }
}
