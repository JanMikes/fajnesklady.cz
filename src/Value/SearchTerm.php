<?php

declare(strict_types=1);

namespace App\Value;

/**
 * Normalised input of the portal global search.
 *
 * Matching is diacritics- and case-insensitive without the Postgres `unaccent`
 * extension: both sides are folded with the same character map — here in PHP
 * for the term, and via {@see self::sqlFold()} (`translate(lower(…))`) for the
 * column. Keep {@see self::FROM} / {@see self::TO} in sync with that SQL.
 */
final readonly class SearchTerm
{
    public const int MIN_LENGTH = 2;
    public const int MAX_LENGTH = 100;
    private const int MAX_TOKENS = 5;

    private const string FROM = 'áäčďéěëíňóöřšťúůüýžľĺŕ';
    private const string TO = 'aacdeeeinoorstuuuyzllr';

    /** Folded labels typed in front of identifiers; ignored as tokens. */
    private const array NOISE_TOKENS = ['c.', 'c', 'cislo', 'c.j.', 'vs', 'vs.', 'vs:', 'objednavka', 'smlouva', 'jednotka', 'id', 'id:'];

    /** Shortest hex prefix treated as an identifier (order no. is 8). */
    private const int MIN_ID_PREFIX = 6;

    private const string UUID_PATTERN = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    /**
     * @param list<string> $tokens        folded tokens, each LIKE-escaped (no wildcards)
     * @param string|null  $idKey         dash-less lowercase hex: a whole pasted UUID (also
     *                                    out of a pasted portal URL) or a typed prefix of one
     *                                    — order / contract numbers are the first 8 chars
     * @param string|null  $digits        the digits of a number typed with separators
     *                                    ("777 123 456", "+420 777-123-456"), so it matches
     *                                    as one number instead of three loose tokens
     * @param int|null     $amountInHaler the term read as a CZK amount ("1 200",
     *                                    "1200 Kč", "1 200,50") — bank payments
     */
    private function __construct(
        public string $raw,
        public string $folded, // cleaned, folded tokens joined by one space — the exact-match key
        public array $tokens,
        public ?string $idKey = null,
        public ?string $digits = null,
        public ?int $amountInHaler = null,
    ) {
    }

    public static function fromInput(string $input): ?self
    {
        $raw = trim((string) preg_replace('/\s+/u', ' ', $input));

        // A pasted link / UUID is an exact identifier — take it before the
        // length cap can cut a long URL short.
        if (1 === preg_match(self::UUID_PATTERN, $raw, $uuid)) {
            $key = str_replace('-', '', strtolower($uuid[0]));

            return new self($uuid[0], strtolower($uuid[0]), [$key], idKey: $key);
        }

        $raw = mb_substr($raw, 0, self::MAX_LENGTH);

        if (mb_strlen($raw) < self::MIN_LENGTH) {
            return null;
        }

        $folded = self::fold($raw);

        $tokens = [];
        $clean = [];
        foreach (explode(' ', $folded) as $token) {
            // Phone numbers are matched against a digits-only haystack, so a
            // leading "+" (e.g. "+420") must not prevent the match.
            if (1 === preg_match('/^\+\d+$/', $token)) {
                $token = substr($token, 1);
            }

            // Labels people type in front of identifiers ("#01A0…", "Č. 01A0…",
            // "VS 7800…", "číslo 24") are noise for the haystack match.
            $token = ltrim($token, '#');
            if (in_array($token, self::NOISE_TOKENS, true)) {
                continue;
            }

            if ('' === $token || in_array($token, $tokens, true)) {
                continue;
            }

            $clean[] = $token;
            $tokens[] = self::escapeLike($token);

            if (count($tokens) >= self::MAX_TOKENS) {
                break;
            }
        }

        if ([] === $tokens) {
            return null;
        }

        // `folded` (the exact-match key) without the labels / duplicates, so
        // "VS 7800000001" ranks as an exact VS hit.
        return new self($raw, implode(' ', $clean), $tokens, self::idKey($folded), self::digits($raw), self::amountInHaler($folded));
    }

    /**
     * "01A090D2", "#01a090d2", "Č. 01A090D2", "01a090d2-cae8" → dash-less hex
     * prefix. Requires a digit so plain words made of a–f ("facade") stay text.
     */
    private static function idKey(string $folded): ?string
    {
        $candidate = (string) preg_replace('/^(#|c\.|c\s|cislo\s)\s*/', '', $folded);
        $candidate = str_replace(['-', ' '], '', $candidate);

        if (1 === preg_match('/^[0-9a-f]{'.self::MIN_ID_PREFIX.',32}$/', $candidate) && 1 === preg_match('/\d/', $candidate)) {
            return $candidate;
        }

        return null;
    }

    private static function amountInHaler(string $folded): ?int
    {
        $candidate = str_replace([' ', "\u{a0}"], '', (string) preg_replace('/\s*(kc|czk|,-)$/', '', $folded));

        if (1 !== preg_match('/^(\d{1,7})(?:[.,](\d{1,2}))?$/', $candidate, $m)) {
            return null;
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    private static function digits(string $raw): ?string
    {
        if (1 !== preg_match('/^[\d\s+\-\/().]+$/', $raw) || 1 !== preg_match('/[\s\-\/().]/', $raw)) {
            return null;
        }

        $digits = (string) preg_replace('/\D/', '', $raw);

        return strlen($digits) >= 4 ? $digits : null;
    }

    public static function fold(string $value): string
    {
        $lower = mb_strtolower($value);
        $map = array_combine(mb_str_split(self::FROM), mb_str_split(self::TO));

        return strtr($lower, $map);
    }

    /**
     * SQL expression folding $expression the same way {@see self::fold()} does.
     */
    public static function sqlFold(string $expression): string
    {
        return sprintf("translate(lower(%s), '%s', '%s')", $expression, self::FROM, self::TO);
    }

    private static function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
