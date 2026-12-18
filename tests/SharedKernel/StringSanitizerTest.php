<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\SharedKernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\SharedKernel\StringSanitizer;

class StringSanitizerTest extends TestCase
{
    public function testTruncateShortensOversizedStrings(): void
    {
        $this->assertSame('12345', StringSanitizer::truncate('123456789', 5));
    }

    public function testTruncateLeavesShorterStringsUntouched(): void
    {
        $this->assertSame('abc', StringSanitizer::truncate('abc', 5));
    }

    public function testTruncateIsMultiByteSafe(): void
    {
        // Each of these is one character but multiple bytes in UTF-8.
        $value = 'äöü漢字';
        $this->assertSame('äöü', StringSanitizer::truncate($value, 3));
    }

    public function testStripLineBreaksReplacesCarriageReturnAndNewline(): void
    {
        $this->assertSame('a b c', StringSanitizer::stripLineBreaks("a\rb\nc"));
    }

    public function testStripLineBreaksReplacesEachCharacterOfACrlfPair(): void
    {
        // \r and \n are each replaced independently, so a CRLF pair becomes two spaces.
        $this->assertSame('a  b', StringSanitizer::stripLineBreaks("a\r\nb"));
    }

    public function testStripLineBreaksLeavesOtherWhitespaceUntouched(): void
    {
        $this->assertSame("a b\tc", StringSanitizer::stripLineBreaks("a b\tc"));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function provideTextToClean(): array
    {
        return [
            // Rejected by the API: removed.
            'null byte' => ["ab\x00cd", 'abcd'],
            'control character' => ["ab\x07cd", 'abcd'],
            'delete' => ["ab\x7Fcd", 'abcd'],
            'soft hyphen' => ["ab\u{AD}cd", 'abcd'],
            'zero-width space' => ["ab\u{200B}cd", 'abcd'],
            'direction mark' => ["ab\u{200E}cd", 'abcd'],
            'word joiner' => ["ab\u{2060}cd", 'abcd'],
            'byte order mark' => ["\u{FEFF}abcd", 'abcd'],
            'private use' => ["ab\u{E000}cd", 'abcd'],
            'joined emoji' => ["👨\u{200D}👩", '👨👩'],
            // Line breaks: the words must stay apart.
            'line feed' => ["ab\ncd", 'ab cd'],
            'carriage return' => ["ab\rcd", 'ab cd'],
            'next line' => ["ab\u{85}cd", 'ab cd'],
            'line separator' => ["ab\u{2028}cd", 'ab cd'],
            'paragraph separator' => ["ab\u{2029}cd", 'ab cd'],
            // Accepted by the API: kept.
            'tab' => ["ab\tcd", "ab\tcd"],
            'no-break space' => ["ab\u{A0}cd", "ab\u{A0}cd"],
            'accents' => ['Zürich, Genève', 'Zürich, Genève'],
            'emoji' => ['ab😀cd', 'ab😀cd'],
            'Chinese' => ['東京', '東京'],
            'Arabic' => ['شارع', 'شارع'],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('provideTextToClean')]
    public function testClean(string $value, string $expected): void
    {
        $this->assertSame($expected, StringSanitizer::clean($value));
    }

    public function testCleanKeepsNull(): void
    {
        $this->assertNull(StringSanitizer::clean(null, 10));
    }

    public function testCleanRepairsBrokenEncoding(): void
    {
        $this->assertSame('Gen?ve', StringSanitizer::clean("Gen\xE8ve"));
    }

    public function testCleanShortensAfterRemovingCharacters(): void
    {
        $this->assertSame('abc', StringSanitizer::clean("\u{200B}\u{200B}abcd", 3));
    }

    public function testRepairEncodingLeavesValidTextUntouched(): void
    {
        $this->assertSame("Zürich 👨\u{200D}👩\n", StringSanitizer::repairEncoding("Zürich 👨\u{200D}👩\n"));
    }
}
