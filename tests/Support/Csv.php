<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

/**
 * Builds CSV files for tests from compact row arrays.
 */
final class Csv
{
    public const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

    /** @var list<string> */
    private static array $files = [];

    /**
     * A valid row with overrides, e.g. Csv::row(['email' => 'x@y.nz']).
     *
     * @param array<string, string> $overrides
     */
    public static function row(array $overrides = []): string
    {
        $values = array_merge([
            'email' => 'ana@example.com',
            'first_name' => 'Ana',
            'last_name' => 'Lee',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-01T09:00:00',
            'ends_at' => '2026-11-01T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-01T08:00:00',
        ], $overrides);
        return implode(',', array_map(
            static fn (string $v): string => (str_contains($v, ',') || str_contains($v, '"')) ? '"' . str_replace('"', '""', $v) . '"' : $v,
            $values,
        ));
    }

    /** @param list<string> $rows */
    public static function file(array $rows, string $header = self::HEADER): string
    {
        return self::raw($header . "\n" . implode("\n", $rows) . "\n");
    }

    public static function raw(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sync-test-') . '.csv';
        file_put_contents($path, $content);
        self::$files[] = $path;
        return $path;
    }

    public static function cleanup(): void
    {
        foreach (self::$files as $file) {
            @unlink($file);
        }
        self::$files = [];
    }
}
