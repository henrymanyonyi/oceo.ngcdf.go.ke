<?php

namespace App\Support;

/**
 * The foreign currencies an international rate may be agreed in (4 December 2026). Money in the system is always
 * Kenya shillings (App\Support\Money): a foreign rate is typed together with what it converts to in shillings, and
 * every total, budget line and report uses the shillings figure only.
 */
final class Currency
{
    public const DEFAULT = 'USD';

    /** @var array<string, string> code => name */
    public const NAMES = ['USD' => 'US dollars', 'EUR' => 'Euros', 'GBP' => 'British pounds'];

    public static function isKnown(?string $code): bool
    {
        return $code !== null && isset(self::NAMES[$code]);
    }

    /** "USD 200.00". */
    public static function format(string $code, int $cents): string
    {
        return $code.' '.Money::format($cents);
    }

    /**
     * Shillings per one unit of the foreign currency, from the foreign and converted amounts (both in cents),
     * to six decimals as a string: integer arithmetic only (BR-09).
     */
    public static function exchangeRate(int $foreignCents, int $localCents): string
    {
        if ($foreignCents <= 0) {
            return '0.000000';
        }
        $micro = intdiv($localCents * 1_000_000 + intdiv($foreignCents, 2), $foreignCents);

        return intdiv($micro, 1_000_000).'.'.str_pad((string) ($micro % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** The rate as people say it: "129.50", at most four decimals, trailing zeros dropped beyond two. */
    public static function displayRate(?string $exchange): string
    {
        if ($exchange === null || $exchange === '') {
            return '';
        }
        $text = rtrim(rtrim(number_format((float) $exchange, 4, '.', ''), '0'), '.');
        [$whole, $fraction] = array_pad(explode('.', $text), 2, '');

        return number_format((int) $whole).'.'.str_pad($fraction, 2, '0');
    }
}
