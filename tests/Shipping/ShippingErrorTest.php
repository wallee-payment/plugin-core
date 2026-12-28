<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Shipping;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Shipping\ErrorCode;
use Wallee\PluginCore\Shipping\ShippingError;

class ShippingErrorTest extends TestCase
{
    public function testItCarriesTheCodeAndTheMessage(): void
    {
        $error = new ShippingError(ErrorCode::COUNTRY_UNAVAILABLE, 'We do not ship to the selected country.');

        $this->assertSame(ErrorCode::COUNTRY_UNAVAILABLE, $error->code);
        $this->assertSame('We do not ship to the selected country.', $error->message);
    }

    public function testItTrimsTheMessage(): void
    {
        $error = new ShippingError(ErrorCode::POSTCODE_UNAVAILABLE, "  We do not deliver to this postcode.\n");

        $this->assertSame('We do not deliver to this postcode.', $error->message);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankMessageProvider(): array
    {
        return ['empty' => [''], 'whitespace' => [" \t\n"]];
    }

    /**
     * The documentation makes the message required: it is what the wallet shows the customer.
     */
    #[DataProvider('blankMessageProvider')]
    public function testItRefusesABlankMessage(string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ShippingError(ErrorCode::ADDRESS_UNAVAILABLE, $message);
    }

    public function testItSerializesToTheDocumentedShape(): void
    {
        $error = new ShippingError(ErrorCode::COUNTRY_UNAVAILABLE, 'We do not ship to the selected country.');

        $this->assertSame(
            '{"error":"COUNTRY_UNAVAILABLE","message":"We do not ship to the selected country."}',
            json_encode($error),
        );
    }
}
