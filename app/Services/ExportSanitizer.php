<?php

namespace App\Services;

/**
 * Prevents spreadsheet formula injection (CSV/XLSX) when exporting user-supplied
 * strings to Microsoft Excel, LibreOffice Calc, or Google Sheets.
 */
class ExportSanitizer
{
    /**
     * Neutralize leading spreadsheet formula triggers (=, +, -, @, tab, CR)
     * by prefixing with a single quote.
     */
    public static function neutralizeFormula(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str === '') {
            return '';
        }

        // Check after optional leading whitespace/control characters as well as index 0
        if (preg_match('/^[\x00-\x20\s]*[=+\-@|]/u', $str) === 1 || in_array($str[0], ["\t", "\r", "\n"], true)) {
            return "'" . $str;
        }

        return $str;
    }
}
