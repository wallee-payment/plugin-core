<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\SharedKernel;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareInterface;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;

/**
 * withHeader() from the trait copies the object and replaces every dependency that can
 * carry a header with its copy, leaving the other dependencies and the original as they were.
 */
class RequestHeaderAwareTraitTest extends TestCase
{
    public function testEveryHeaderAwareDependencyIsReplacedByItsCopy(): void
    {
        $gatewayCopy = $this->createMock(RequestHeaderAwareInterface::class);
        $gateway = $this->createMock(RequestHeaderAwareInterface::class);
        $gateway->expects($this->once())->method('withHeader')->with('x-checkout-type', 'blocks')->willReturn($gatewayCopy);
        $innerServiceCopy = $this->createMock(RequestHeaderAwareInterface::class);
        $innerService = $this->createMock(RequestHeaderAwareInterface::class);
        $innerService->expects($this->once())->method('withHeader')->with('x-checkout-type', 'blocks')->willReturn($innerServiceCopy);
        $plain = new \stdClass();
        $service = new class ($gateway, $innerService, $plain) {
            use RequestHeaderAwareTrait;

            public function __construct(
                public RequestHeaderAwareInterface $gateway,
                public RequestHeaderAwareInterface $innerService,
                public \stdClass $plain,
            ) {
            }
        };

        $copy = $service->withHeader('x-checkout-type', 'blocks');

        $this->assertNotSame($service, $copy);
        $this->assertSame($gatewayCopy, $copy->gateway);
        $this->assertSame($innerServiceCopy, $copy->innerService);
        $this->assertSame($plain, $copy->plain);
        $this->assertSame($gateway, $service->gateway);
        $this->assertSame($innerService, $service->innerService);
    }
}
