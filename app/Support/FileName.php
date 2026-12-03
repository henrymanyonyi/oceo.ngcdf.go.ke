<?php

namespace App\Support;

/**
 * File names made from a memo reference (3 December 2026): `OCEO/HR/ADM/001/2026` is saved as
 * `OCEO_HR_ADM_001_2026.pdf`. Slashes, backslashes, spaces and every other character a file system or a
 * download header may refuse become one underscore; letters, digits, hyphens and dots stay. The reference
 * printed inside the memo is never changed.
 */
final class FileName
{
    public static function fromReference(?string $reference, string $extension = 'pdf', string $fallback = 'memo'): string
    {
        $base = (string) $reference;
        // Accents and other marks are reduced to plain letters where possible, so the name is the same everywhere.
        $base = (string) (function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $base) : $base);
        $base = (string) preg_replace('/[^A-Za-z0-9.\-]+/', '_', $base);
        $base = (string) preg_replace('/_{2,}/', '_', $base);
        $base = trim($base, "_.- \t");

        if ($base === '' || in_array(strtoupper($base), ['CON', 'PRN', 'AUX', 'NUL'], true)) {
            $base = $fallback;
        }

        return mb_substr($base, 0, 120).'.'.ltrim($extension, '.');
    }
}
