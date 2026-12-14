<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\Normaliser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormaliserTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function emails(): iterable
    {
        yield 'case and spaces' => ['  USER15@Example.COM ', 'user15@example.com'];
        yield 'non-breaking space' => ["\u{00A0}a@b.nz\u{00A0}", 'a@b.nz'];
        yield 'mailto prefix' => ['mailto:Jane@Uni.ac.nz', 'jane@uni.ac.nz'];
        yield 'angle brackets' => ['<jane@uni.ac.nz>', 'jane@uni.ac.nz'];
        yield 'zero-width space' => ["jane\u{200B}@uni.ac.nz", 'jane@uni.ac.nz'];
    }

    #[DataProvider('emails')]
    public function testEmailsNormaliseToOneIdentity(string $input, string $expected): void
    {
        self::assertSame($expected, Normaliser::email($input));
    }

    /** @return iterable<string, array{string, string}> */
    public static function names(): iterable
    {
        yield 'all caps' => ['JANE', 'Jane'];
        yield 'all lower with apostrophe' => ["o'brien", "O'Brien"];
        yield 'hyphenated caps' => ['MARY-JANE', 'Mary-Jane'];
        yield 'mixed case kept' => ['McDonald', 'McDonald'];
        yield 'particles kept when mixed' => ['van der Berg', 'van der Berg'];
        yield 'extra whitespace collapsed' => ["  Te   Aroha\t", 'Te Aroha'];
        yield 'macron kept, caps fixed' => ['MĀORI', 'Māori'];
        yield 'NFD composed to NFC' => ["Zoe\u{0308}", 'Zoë'];
    }

    #[DataProvider('names')]
    public function testDisplayNames(string $input, string $expected): void
    {
        self::assertSame($expected, Normaliser::displayName($input));
    }

    public function testCourseCodesAreUppercasedAndTrimmed(): void
    {
        self::assertSame('CS101', Normaliser::courseCode(' cs101 '));
    }
}
