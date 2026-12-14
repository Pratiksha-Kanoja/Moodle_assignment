<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Pure string normalisation rules. Kept separate from validation so the
 * rules are easy to find, test and change.
 */
final class Normaliser
{
    /**
     * Trim (including non-breaking and zero-width spaces), strip control
     * characters, collapse internal whitespace and apply Unicode NFC.
     */
    public static function text(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        $value = self::nfc($value);
        $value = (string) preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $value);
        $value = (string) preg_replace('/[\p{Cc}\p{Z}]+/u', ' ', $value);
        return trim($value);
    }

    /**
     * Email identifies a person, so two spellings of one address must map
     * to the same key: trim, drop a "mailto:" prefix or <angle brackets>,
     * lower-case. Lower-casing the local part is technically lossy per RFC
     * 5321 but no real mail system distinguishes case, and SIS exports do.
     */
    public static function email(?string $value): string
    {
        $value = self::text($value);
        if (stripos($value, 'mailto:') === 0) {
            $value = substr($value, 7);
        }
        if (str_starts_with($value, '<') && str_ends_with($value, '>')) {
            $value = substr($value, 1, -1);
        }
        return mb_strtolower(trim($value), 'UTF-8');
    }

    /**
     * Display names: whitespace cleaned, and names exported entirely in
     * upper or lower case are converted to title case ("JANE O'BRIEN" ->
     * "Jane O'Brien"). Mixed-case names are kept exactly as given, because
     * "McDonald" or "van der Berg" cannot be reconstructed by a rule.
     */
    public static function displayName(?string $value): string
    {
        $value = self::text($value);
        if ($value === '' || !preg_match('/\p{L}/u', $value)) {
            return $value;
        }
        $isAllUpper = $value === mb_strtoupper($value, 'UTF-8');
        $isAllLower = $value === mb_strtolower($value, 'UTF-8');
        if (!$isAllUpper && !$isAllLower) {
            return $value;
        }
        $lower = mb_strtolower($value, 'UTF-8');
        // Capitalise the first letter of the string and after a space,
        // hyphen or apostrophe: "mary-jane o'neil" -> "Mary-Jane O'Neil".
        return (string) preg_replace_callback(
            "/(^|[\\s\\-'\x{2019}])(\\p{Ll})/u",
            static fn (array $m): string => $m[1] . mb_strtoupper($m[2], 'UTF-8'),
            $lower,
        );
    }

    public static function courseCode(?string $value): string
    {
        return mb_strtoupper(self::text($value), 'UTF-8');
    }

    public static function keyword(?string $value): string
    {
        return mb_strtolower(self::text($value), 'UTF-8');
    }

    private static function nfc(string $value): string
    {
        if (class_exists(\Normalizer::class)) {
            $normalised = \Normalizer::normalize($value, \Normalizer::FORM_C);
            if (is_string($normalised)) {
                return $normalised;
            }
        }
        return $value;
    }
}
