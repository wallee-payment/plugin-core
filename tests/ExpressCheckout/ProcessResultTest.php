<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\ProcessResult;
use Wallee\PluginCore\SharedKernel\Url;

class ProcessResultTest extends TestCase
{
    public function testItCarriesTheRedirectUrl(): void
    {
        $redirectUrl = new Url('https://portal.example.com/3ds/challenge/42');

        $result = new ProcessResult($redirectUrl);

        $this->assertSame($redirectUrl, $result->redirectUrl);
    }

    /**
     * The process response carries no reliable transaction reference, so exposing a nullable field
     * here would look authoritative and hand back null on the very path a shop needs it. The
     * transaction is read back from the session instead.
     */
    public function testItExposesNothingBesidesTheRedirectUrl(): void
    {
        $properties = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            (new \ReflectionClass(ProcessResult::class))->getProperties(),
        );

        $this->assertSame(['redirectUrl'], $properties);
    }

    public function testItStringifiesAsJsonForLogging(): void
    {
        $result = new ProcessResult(new Url('https://shop.example.com/checkout/success'));

        $this->assertSame('{"redirectUrl":"https://shop.example.com/checkout/success"}', (string) $result);
    }
}
