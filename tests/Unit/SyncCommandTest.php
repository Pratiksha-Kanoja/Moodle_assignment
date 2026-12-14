<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\SyncCommand;
use EnrolmentSync\Cli\UsageException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SyncCommandTest extends TestCase
{
    public function testParsesBothOptionStyles(): void
    {
        self::assertSame(
            ['file' => 'a.csv', 'dry-run' => true, 'format' => 'json'],
            SyncCommand::parseOptions(['--file', 'a.csv', '--dry-run', '--format=json'], ['file', 'format'], ['dry-run']),
        );
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function badArguments(): iterable
    {
        yield 'no command' => [[], 'No command given'];
        yield 'unknown command' => [['sync'], 'Unknown command'];
        yield 'missing --file' => [['import'], 'needs --file'];
        yield '--file without value' => [['import', '--file'], '--file needs a value'];
        yield 'unknown option' => [['import', '--file', 'a', '--force'], 'Unknown option --force'];
        yield 'bad format' => [['import', '--file', 'a', '--format=xml'], 'json or text'];
        yield 'flag with value' => [['import', '--file', 'a', '--dry-run=yes'], 'does not take a value'];
        yield 'positional' => [['import', 'a.csv'], 'Unexpected argument'];
        yield 'extra on create-schema' => [['create-schema', '--now'], 'Unknown option'];
    }

    /** @param list<string> $argv */
    #[DataProvider('badArguments')]
    public function testInvalidArgumentsExitWithUsageErrorAndNeverTouchTheDatabase(array $argv, string $message): void
    {
        $out = fopen('php://memory', 'w+b');
        $err = fopen('php://memory', 'w+b');
        $command = new SyncCommand(static fn () => throw new \LogicException('must not connect'), $out, $err);

        self::assertSame(SyncCommand::EXIT_USAGE, $command->run($argv));
        rewind($err);
        self::assertStringContainsString($message, (string) stream_get_contents($err));
        rewind($out);
        self::assertSame('', stream_get_contents($out));
    }

    public function testDuplicateOptionIsRejected(): void
    {
        $this->expectException(UsageException::class);
        SyncCommand::parseOptions(['--file=a', '--file=b'], ['file'], []);
    }
}
