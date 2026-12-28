<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\SessionToken;

class SessionTokenTest extends TestCase
{
    public function testItCarriesTheTokenThePortalIssued(): void
    {
        $token = new SessionToken('tok_live_abc123');

        $this->assertSame('tok_live_abc123', $token->value);
    }

    public function testItStringifiesAndSerializesToItsRawValue(): void
    {
        $token = new SessionToken('tok_live_abc123');

        $this->assertSame('tok_live_abc123', (string) $token);
        $this->assertSame('tok_live_abc123', $token->jsonSerialize());
        $this->assertSame('"tok_live_abc123"', json_encode($token));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function blankTokenProvider(): array
    {
        return [
            'empty string' => [''],
            'spaces only' => ['   '],
            'whitespace only' => ["\t\n "],
        ];
    }

    #[DataProvider('blankTokenProvider')]
    public function testItRejectsABlankToken(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Express Checkout session token must not be blank.');

        new SessionToken($value);
    }
}
