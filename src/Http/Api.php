<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\RowResult;

/**
 * The HTTP API used by the web UI. A thin adapter: every decision is made by
 * the shared Importer.
 *
 *   GET  /api/health
 *   POST /api/imports                    multipart "file" -> upload + preview
 *   GET  /api/imports/{id}               metadata and reports
 *   GET  /api/imports/{id}/rows          ?stage=preview|result&action=&reason=&q=&offset=&limit=
 *   POST /api/imports/{id}/preview       re-run the preview against the current database
 *   POST /api/imports/{id}/apply         apply (only after a preview)
 *   GET  /api/imports/{id}/rejects.csv   ?stage=preview|result
 */
final class Api
{
    private const MAX_PAGE = 500;

    /** @param \Closure(): Importer $importer lazy so /health and 404s need no database */
    public function __construct(
        private readonly \Closure $importer,
        private readonly UploadRepository $uploads,
    ) {
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $files $_FILES
     */
    public function handle(string $method, string $path, array $query, array $files): Response
    {
        try {
            $path = '/' . trim($path, '/');
            if ($path === '/api/health' && $method === 'GET') {
                return Response::json(['ok' => true]);
            }
            if ($path === '/api/imports') {
                return $method === 'POST' ? $this->upload($files) : Response::error(405, 'Use POST to upload a file.');
            }
            if (preg_match('#^/api/imports/([^/]+)(?:/(rows|preview|apply|rejects\.csv))?$#', $path, $m)) {
                $id = $m[1];
                if (!$this->uploads->exists($id)) {
                    return Response::error(404, 'No such upload.');
                }
                return match ([$method, $m[2] ?? '']) {
                    ['GET', ''] => Response::json($this->uploads->meta($id)),
                    ['GET', 'rows'] => $this->rows($id, $query),
                    ['POST', 'preview'] => $this->preview($id),
                    ['POST', 'apply'] => $this->apply($id),
                    ['GET', 'rejects.csv'] => $this->rejects($id, $query),
                    default => Response::error(405, 'Method not allowed.'),
                };
            }
            return Response::error(404, 'Not found.');
        } catch (ImportException $e) {
            $status = match ($e->kind) {
                ImportException::CONCURRENT => 409,
                ImportException::FILE => 422,
                ImportException::SCHEMA, ImportException::DATABASE => 503,
                default => 500,
            };
            return Response::error($status, $e->getMessage(), $e->kind);
        } catch (\InvalidArgumentException $e) {
            return Response::error(400, $e->getMessage());
        } catch (\Throwable $e) {
            error_log((string) $e);
            return Response::error(500, 'Unexpected server error.');
        }
    }

    /** @param array<string, mixed> $files */
    private function upload(array $files): Response
    {
        $file = $files['file'] ?? null;
        if (!is_array($file) || !isset($file['error'])) {
            return Response::error(400, 'Send the CSV as multipart form field "file".');
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $message = match ($file['error']) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server accepts.',
                UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                default => 'The upload failed (code ' . $file['error'] . ').',
            };
            return Response::error(400, $message);
        }
        $id = $this->uploads->create((string) $file['tmp_name'], (string) ($file['name'] ?? 'upload.csv'));
        try {
            return $this->preview($id, 201);
        } catch (ImportException $e) {
            // Keep the upload so the user sees why it failed, but report it.
            $meta = $this->uploads->meta($id);
            $meta['error'] = $e->getMessage();
            $this->uploads->saveMeta($id, $meta);
            throw $e;
        }
    }

    private function preview(string $id, int $status = 200): Response
    {
        $meta = $this->uploads->meta($id);
        [$write, $publish, $discard] = $this->uploads->rowWriter($id, 'preview');
        try {
            $report = ($this->importer)()->preview($this->uploads->csvPath($id), $write, (string) $meta['name']);
        } catch (\Throwable $e) {
            $discard();
            throw $e;
        }
        $publish();
        $meta['preview'] = $report->toArray() + ['at' => gmdate('c')];
        unset($meta['error']);
        $this->uploads->saveMeta($id, $meta);
        return Response::json($meta, $status);
    }

    private function apply(string $id): Response
    {
        $meta = $this->uploads->meta($id);
        if (($meta['preview'] ?? null) === null) {
            return Response::error(409, 'Preview this file before applying it.', 'preview_required');
        }
        if (hash_file('sha256', $this->uploads->csvPath($id)) !== $meta['sha256']) {
            return Response::error(409, 'The stored file changed after it was previewed.', 'file_changed');
        }
        [$write, $publish, $discard] = $this->uploads->rowWriter($id, 'result');
        try {
            $report = ($this->importer)()->apply($this->uploads->csvPath($id), $write, (string) $meta['name']);
        } catch (\Throwable $e) {
            $discard();
            throw $e;
        }
        $publish();
        $meta['result'] = $report->toArray() + ['at' => gmdate('c')];
        $this->uploads->saveMeta($id, $meta);
        return Response::json($meta);
    }

    /** @param array<string, string> $query */
    private function rows(string $id, array $query): Response
    {
        $stage = $query['stage'] ?? 'preview';
        $actions = self::csvList($query['action'] ?? '');
        $reasons = self::csvList($query['reason'] ?? '');
        $search = mb_strtolower(trim($query['q'] ?? ''));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        $limit = min(self::MAX_PAGE, max(1, (int) ($query['limit'] ?? 100)));

        $total = 0;
        $page = [];
        foreach ($this->uploads->rows($id, $stage) as $row) {
            if ($actions !== [] && !in_array($row['action'], $actions, true)) {
                continue;
            }
            if ($reasons !== [] && !in_array($row['reason'], $reasons, true)) {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower(implode(' ', array_map('strval', (array) $row['raw'])) . ' ' . $row['message']), $search)) {
                continue;
            }
            if ($total >= $offset && count($page) < $limit) {
                $page[] = $row;
            }
            $total++;
        }
        return Response::json(['total' => $total, 'offset' => $offset, 'limit' => $limit, 'rows' => $page]);
    }

    /** @param array<string, string> $query */
    private function rejects(string $id, array $query): Response
    {
        $stage = $query['stage'] ?? 'preview';
        if (!$this->uploads->hasRows($id, $stage)) {
            return Response::error(404, "There are no {$stage} results for this upload yet.");
        }
        $columns = (new CsvReader($this->uploads->csvPath($id)))->headerColumns();
        $rows = $this->uploads->rows($id, $stage);
        return Response::stream('text/csv; charset=utf-8', 'rejects.csv', static function ($out) use ($columns, $rows): void {
            $writer = new \EnrolmentSync\Import\RejectsCsvWriter($out, $columns);
            foreach ($rows as $row) {
                $writer->write(new RowResult(
                    (int) $row['line'],
                    \EnrolmentSync\Import\Action::from($row['action']),
                    \EnrolmentSync\Import\Reason::from($row['reason']),
                    (string) $row['message'],
                    [],
                    (array) $row['raw'],
                ));
            }
        });
    }

    /** @return list<string> */
    private static function csvList(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }
}
