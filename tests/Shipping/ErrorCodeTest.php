<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Shipping;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Shipping\ErrorCode;

class ErrorCodeTest extends TestCase
{
    /**
     * The codes the Express Checkout documentation lists. The Wallee Portal maps
     * each one onto the wallet's own error, so a code outside this list has nowhere to go.
     */
    public function testItHoldsExactlyTheDocumentedCodes(): void
    {
        $this->assertSame(
            [
                'ADDRESS_UNAVAILABLE',
                'COUNTRY_UNAVAILABLE',
                'STATE_UNAVAILABLE',
                'POSTCODE_UNAVAILABLE',
                'SHIPPING_METHOD_UNAVAILABLE',
                'STORE_UNAVAILABLE',
            ],
            array_map(static fn (ErrorCode $code): string => $code->value, ErrorCode::cases()),
        );
    }

    public function testEachCaseIsBackedByItsOwnName(): void
    {
        foreach (ErrorCode::cases() as $code) {
            $this->assertSame($code->name, $code->value);
        }
    }

    public function testItParsesAKnownCodeAndRejectsAnInventedOne(): void
    {
        $this->assertSame(ErrorCode::COUNTRY_UNAVAILABLE, ErrorCode::from('COUNTRY_UNAVAILABLE'));
        $this->assertNull(ErrorCode::tryFrom('UNSUPPORTED_COUNTRY'));
    }
}
