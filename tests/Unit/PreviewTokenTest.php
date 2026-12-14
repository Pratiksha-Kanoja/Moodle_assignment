<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Mcp\PreviewToken;
use PHPUnit\Framework\TestCase;

final class PreviewTokenTest extends TestCase
{
    private const SECRET = '0123456789abcdef0123456789abcdef';

    public function testAcceptsTheTokenForTheSameUnchangedFile(): void
    {
        $tokens = new PreviewToken(self::SECRET);
        self::assertNull($tokens->verify($tokens->issue('/data/a.csv', 'abc'), '/data/a.csv', 'abc'));
    }

    public function testRefusesOtherFilesChangedFilesForgeriesAndExpiredTokens(): void
    {
        $now = 1_000;
        $tokens = new PreviewToken(self::SECRET, 60, static function () use (&$now): int {
            return $now;
        });
        $token = $tokens->issue('/data/a.csv', 'abc');

        self::assertStringContainsString('different file', (string) $tokens->verify($token, '/data/b.csv', 'abc'));
        self::assertStringContainsString('changed', (string) $tokens->verify($token, '/data/a.csv', 'xyz'));
        self::assertStringContainsString('not issued', (string) $tokens->verify($token . 'x', '/data/a.csv', 'abc'));
        self::assertStringContainsString('not issued', (string) (new PreviewToken(str_repeat('z', 32)))->verify($token, '/data/a.csv', 'abc'));
        $now = 2_000;
        self::assertStringContainsString('expired', (string) $tokens->verify($token, '/data/a.csv', 'abc'));
    }
}
