<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Import\Importer;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\RowResult;

/**
 * Minimal MCP server over stdio (newline-delimited JSON-RPC 2.0) exposing the
 * import core as two tools: preview_import and apply_import.
 */
final class McpServer
{
    private const PROTOCOL_VERSION = '2025-06-18';
    private const SAMPLE_ROWS = 50;

    /** @param \Closure(): Importer $importer */
    public function __construct(
        private readonly \Closure $importer,
        private readonly PreviewToken $tokens,
    ) {
    }

    /**
     * @param resource $in
     * @param resource $out
     */
    public function serve($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            if (trim($line) === '') {
                continue;
            }
            $response = $this->handleLine($line);
            if ($response !== null) {
                fwrite($out, json_encode($response, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                fflush($out);
            }
        }
    }

    /** @return array<string, mixed>|null null for notifications */
    public function handleLine(string $line): ?array
    {
        $request = json_decode($line, true);
        if (!is_array($request) || ($request['jsonrpc'] ?? null) !== '2.0' || !isset($request['method'])) {
            return self::error(null, -32700, 'Parse error: expected a JSON-RPC 2.0 request.');
        }
        $id = $request['id'] ?? null;
        $isNotification = !array_key_exists('id', $request);
        $params = is_array($request['params'] ?? null) ? $request['params'] : [];

        $result = match ($request['method']) {
            'initialize' => [
                'protocolVersion' => self::PROTOCOL_VERSION,
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1.0.0'],
                'instructions' => 'Call preview_import first and show the preview to a human. '
                    . 'apply_import needs the token preview_import returned for the same, unchanged file.',
            ],
            'ping' => new \stdClass(),
            'tools/list' => ['tools' => self::tools()],
            'tools/call' => $this->callTool((string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? [])),
            default => null,
        };
        if ($isNotification) {
            return null;
        }
        if ($result === null) {
            return self::error($id, -32601, "Method not found: {$request['method']}");
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callTool(string $name, array $args): array
    {
        try {
            return match ($name) {
                'preview_import' => $this->preview($args),
                'apply_import' => $this->apply($args),
                default => self::toolError("Unknown tool \"{$name}\"."),
            };
        } catch (ImportException $e) {
            return self::toolError($e->getMessage());
        }
    }

    /** @param array<string, mixed> $args */
    private function preview(array $args): array
    {
        [$path, $sha] = $this->resolve($args);
        $sample = [];
        $report = ($this->importer)()->preview($path, static function (RowResult $row) use (&$sample): void {
            if ($row->action->value !== 'unchanged' && count($sample) < self::SAMPLE_ROWS) {
                $sample[] = ['line' => $row->line, 'action' => $row->action->value, 'reason' => $row->reason->value, 'message' => $row->message, 'changes' => (object) $row->changes];
            }
        });
        $data = $report->toArray() + [
            'sample_rows' => $sample,
            'token' => $this->tokens->issue($path, $sha),
        ];
        return self::toolResult($data, sprintf(
            "Preview of %s: %d rows; create %d, update %d, unchanged %d, skip %d, conflict %d; %d stored enrolment(s) would be removed.\n"
            . 'Show this to the user. To apply, call apply_import with the same path and token.',
            $report->fileName,
            $report->rows,
            $report->actions['create'],
            $report->actions['update'],
            $report->actions['unchanged'],
            $report->actions['skip'],
            $report->actions['conflict'],
            $report->removals,
        ));
    }

    /** @param array<string, mixed> $args */
    private function apply(array $args): array
    {
        $token = $args['token'] ?? null;
        if (!is_string($token) || $token === '') {
            return self::toolError('apply_import requires the token returned by preview_import. Preview the file first.');
        }
        [$path, $sha] = $this->resolve($args);
        $problem = $this->tokens->verify($token, $path, $sha);
        if ($problem !== null) {
            return self::toolError('Refusing to apply: ' . $problem);
        }
        $report = ($this->importer)()->apply($path);
        return self::toolResult($report->toArray(), sprintf(
            'Applied %s: create %d, update %d, unchanged %d, skip %d, conflict %d; removed %d.',
            $report->fileName,
            $report->actions['create'],
            $report->actions['update'],
            $report->actions['unchanged'],
            $report->actions['skip'],
            $report->actions['conflict'],
            $report->removed,
        ));
    }

    /**
     * @param array<string, mixed> $args
     * @return array{0: string, 1: string} real path and sha256
     */
    private function resolve(array $args): array
    {
        $path = $args['path'] ?? null;
        if (!is_string($path) || $path === '') {
            throw new ImportException('The "path" argument (a CSV file path) is required.', ImportException::FILE);
        }
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new ImportException("File not found or not readable: {$path}", ImportException::FILE);
        }
        return [$real, (string) hash_file('sha256', $real)];
    }

    /** @return list<array<string, mixed>> */
    private static function tools(): array
    {
        return [
            [
                'name' => 'preview_import',
                'description' => 'Classify every row of an enrolment CSV (create/update/unchanged/skip/conflict with a reason) '
                    . 'without changing the database. Returns counts, sample rows, removals and a token for apply_import.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['path' => ['type' => 'string', 'description' => 'Path to the CSV file']],
                    'required' => ['path'],
                ],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply an enrolment CSV so the database matches it. Requires the token preview_import '
                    . 'issued for the same unchanged file.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => ['type' => 'string', 'description' => 'Path to the CSV file'],
                        'token' => ['type' => 'string', 'description' => 'Token from preview_import'],
                    ],
                    'required' => ['path', 'token'],
                ],
            ],
        ];
    }

    /** @param array<string, mixed> $data */
    private static function toolResult(array $data, string $summary): array
    {
        return [
            'content' => [
                ['type' => 'text', 'text' => $summary],
                ['type' => 'text', 'text' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)],
            ],
            'structuredContent' => $data,
            'isError' => false,
        ];
    }

    private static function toolError(string $message): array
    {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }

    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
