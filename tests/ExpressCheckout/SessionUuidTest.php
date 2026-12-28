<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;

class SessionUuidTest extends TestCase
{
    public function testGenerateProducesACanonicalVersion4Uuid(): void
    {
        $uuid = SessionUuid::generate();

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid->value,
        );
    }

    public function testGenerateProducesADistinctValueEachTime(): void
    {
        $values = [];

        for ($i = 0; $i < 50; ++$i) {
            $values[] = SessionUuid::generate()->value;
        }

        $this->assertCount(50, array_unique($values));
    }

    public function testGeneratedValueSurvivesARoundTripThroughFromString(): void
    {
        $uuid = SessionUuid::generate();

        $this->assertTrue($uuid->equals(SessionUuid::fromString($uuid->value)));
    }

    public function testFromStringAcceptsACanonicalUuid(): void
    {
        $uuid = SessionUuid::fromString('3f2504e0-4f89-41d3-9a0c-0305e82c3301');

        $this->assertSame('3f2504e0-4f89-41d3-9a0c-0305e82c3301', $uuid->value);
    }

    public function testFromStringNormalizesCaseAndSurroundingWhitespace(): void
    {
        $uuid = SessionUuid::fromString('  3F2504E0-4F89-41D3-9A0C-0305E82C3301 ');

        $this->assertSame('3f2504e0-4f89-41d3-9a0c-0305e82c3301', $uuid->value);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidUuidProvider(): array
    {
        return [
            'empty string' => [''],
            'sequential order id' => ['10000001'],
            'missing hyphens' => ['3f2504e04f8941d39a0c0305e82c3301'],
            'too short' => ['3f2504e0-4f89-41d3-9a0c-0305e82c330'],
            'too long' => ['3f2504e0-4f89-41d3-9a0c-0305e82c33011'],
            'non-hex characters' => ['3f2504e0-4f89-41d3-9a0c-0305e82c330z'],
            'version 1 uuid' => ['3f2504e0-4f89-11d3-9a0c-0305e82c3301'],
            'invalid variant nibble' => ['3f2504e0-4f89-41d3-1a0c-0305e82c3301'],
            'internal whitespace' => ['3f2504e0-4f89-41d3-9a0c 0305e82c3301'],
        ];
    }

    #[DataProvider('invalidUuidProvider')]
    public function testFromStringRejectsAnythingThatIsNotAVersion4Uuid(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid Express Checkout session UUID.');

        SessionUuid::fromString($value);
    }

    public function testEqualsDistinguishesDifferentSessions(): void
    {
        $uuid = SessionUuid::fromString('3f2504e0-4f89-41d3-9a0c-0305e82c3301');
        $other = SessionUuid::fromString('11111111-2222-4333-8444-555555555555');

        $this->assertFalse($uuid->equals($other));
    }

    public function testItStringifiesAndSerializesToItsRawValue(): void
    {
        $uuid = SessionUuid::fromString('3f2504e0-4f89-41d3-9a0c-0305e82c3301');

        $this->assertSame('3f2504e0-4f89-41d3-9a0c-0305e82c3301', (string) $uuid);
        $this->assertSame('3f2504e0-4f89-41d3-9a0c-0305e82c3301', $uuid->jsonSerialize());
        $this->assertSame('"3f2504e0-4f89-41d3-9a0c-0305e82c3301"', json_encode($uuid));
    }
}
