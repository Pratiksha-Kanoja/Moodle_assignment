<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Mcp\McpServer;
use EnrolmentSync\Mcp\PreviewToken;
use EnrolmentSync\Store\InMemoryStore;
use EnrolmentSync\Tests\Support\Csv;
use EnrolmentSync\Tests\Support\Factory;
use PHPUnit\Framework\TestCase;

final class McpServerTest extends TestCase
{
    private InMemoryStore $store;
    private McpServer $server;
    private int $id = 0;

    protected function setUp(): void
    {
        $this->store = new InMemoryStore();
        $importer = Factory::importer($this->store);
        $this->server = new McpServer(static fn () => $importer, new PreviewToken(str_repeat('k', 32)));
    }

    protected function tearDown(): void
    {
        Csv::cleanup();
    }

    /** @param array<string, mixed> $args */
    private function call(string $tool, array $args): array
    {
        $response = $this->server->handleLine(json_encode([
            'jsonrpc' => '2.0',
            'id' => ++$this->id,
            'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $args],
        ]));
        return $response['result'];
    }

    public function testListsBothTools(): void
    {
        $response = $this->server->handleLine('{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        self::assertSame(['preview_import', 'apply_import'], array_column($response['result']['tools'], 'name'));
    }

    public function testApplyIsRefusedWithoutAPreviewToken(): void
    {
        $path = Csv::file([Csv::row()]);
        self::assertTrue($this->call('apply_import', ['path' => $path])['isError']);
        self::assertTrue($this->call('apply_import', ['path' => $path, 'token' => 'made.up'])['isError']);
        self::assertSame([], $this->store->enrolments);
    }

    public function testPreviewThenApplyWithItsToken(): void
    {
        $path = Csv::file([Csv::row()]);
        $preview = $this->call('preview_import', ['path' => $path]);
        self::assertFalse($preview['isError']);
        self::assertSame([], $this->store->enrolments, 'preview must not write');

        $applied = $this->call('apply_import', ['path' => $path, 'token' => $preview['structuredContent']['token']]);
        self::assertFalse($applied['isError']);
        self::assertCount(1, $this->store->enrolments);
    }

    public function testTokenIsRejectedIfTheFileChangesAfterPreview(): void
    {
        $path = Csv::file([Csv::row()]);
        $token = $this->call('preview_import', ['path' => $path])['structuredContent']['token'];
        file_put_contents($path, "\n" . Csv::row(['email' => 'eve@example.com']), FILE_APPEND);

        $result = $this->call('apply_import', ['path' => $path, 'token' => $token]);
        self::assertTrue($result['isError']);
        self::assertStringContainsString('changed', $result['content'][0]['text']);
    }

    public function testNotificationsGetNoResponseAndUnknownMethodsAnError(): void
    {
        self::assertNull($this->server->handleLine('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        self::assertSame(-32601, $this->server->handleLine('{"jsonrpc":"2.0","id":9,"method":"nope"}')['error']['code']);
        self::assertSame(-32700, $this->server->handleLine('not json')['error']['code']);
    }
}
