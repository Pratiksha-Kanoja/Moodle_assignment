<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\RowResult;

/**
 * Keeps an uploaded file and the row results of its preview / apply on disk,
 * so the UI can page and filter 200,000 rows without holding them in memory.
 *
 * Layout under the storage dir, per upload id:
 *   {id}.csv            the uploaded file, never modified
 *   {id}.json           metadata: original name, sha256, reports
 *   {id}.preview.jsonl  one RowResult per line from the latest preview
 *   {id}.result.jsonl   one RowResult per line from the apply
 */
final class UploadRepository
{
    public function __construct(private readonly string $dir)
    {
    }

    public function create(string $tmpPath, string $originalName): string
    {
        $this->ensureDir();
        $id = bin2hex(random_bytes(12));
        $target = $this->csvPath($id);
        $moved = is_uploaded_file($tmpPath) ? move_uploaded_file($tmpPath, $target) : copy($tmpPath, $target);
        if (!$moved) {
            throw new ImportException('Could not store the uploaded file.', ImportException::FILE);
        }
        $this->saveMeta($id, [
            'id' => $id,
            'name' => basename($originalName),
            'size' => filesize($target),
            'sha256' => hash_file('sha256', $target),
            'uploadedAt' => gmdate('c'),
            'preview' => null,
            'result' => null,
        ]);
        return $id;
    }

    public function exists(string $id): bool
    {
        return self::validId($id) && is_file($this->csvPath($id));
    }

    public function csvPath(string $id): string
    {
        return $this->dir . '/' . $id . '.csv';
    }

    /** @return array<string, mixed> */
    public function meta(string $id): array
    {
        $json = @file_get_contents($this->dir . '/' . $id . '.json');
        return is_string($json) ? (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    /** @param array<string, mixed> $meta */
    public function saveMeta(string $id, array $meta): void
    {
        $path = $this->dir . '/' . $id . '.json';
        file_put_contents($path . '.tmp', json_encode($meta, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        rename($path . '.tmp', $path);
    }

    /**
     * Returns a row sink and a function that publishes the rows once the run
     * succeeded (written to a temp file first so a failed run leaves the
     * previous results intact).
     *
     * @return array{0: callable(RowResult): void, 1: callable(): void, 2: callable(): void}
     */
    public function rowWriter(string $id, string $stage): array
    {
        $final = $this->rowsPath($id, $stage);
        $tmp = $final . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $handle = fopen($tmp, 'wb');
        if ($handle === false) {
            throw new ImportException('Could not write results to storage.', ImportException::FILE);
        }
        $write = static function (RowResult $row) use ($handle): void {
            fwrite($handle, json_encode($row->toArray(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        };
        $publish = static function () use ($handle, $tmp, $final): void {
            fclose($handle);
            rename($tmp, $final);
        };
        $discard = static function () use ($handle, $tmp): void {
            if (is_resource($handle)) {
                fclose($handle);
            }
            @unlink($tmp);
        };
        return [$write, $publish, $discard];
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function rows(string $id, string $stage): \Generator
    {
        $handle = @fopen($this->rowsPath($id, $stage), 'rb');
        if ($handle === false) {
            return;
        }
        try {
            while (($line = fgets($handle)) !== false) {
                yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($handle);
        }
    }

    public function hasRows(string $id, string $stage): bool
    {
        return is_file($this->rowsPath($id, $stage));
    }

    private function rowsPath(string $id, string $stage): string
    {
        if (!in_array($stage, ['preview', 'result'], true)) {
            throw new \InvalidArgumentException('stage must be preview or result');
        }
        return $this->dir . '/' . $id . '.' . $stage . '.jsonl';
    }

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^[a-f0-9]{24}$/', $id);
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new ImportException("Storage directory {$this->dir} cannot be created.", ImportException::FILE);
        }
    }
}
