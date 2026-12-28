<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout\Exception;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\SharedKernel\AbstractDomainException;

class ExpressCheckoutExceptionTest extends TestCase
{
    public function testItIsADomainExceptionCarryingBothMessages(): void
    {
        $exception = new ExpressCheckoutException(
            'Session 42 could not be read: connection reset.',
            new LocalizedString('The payment could not be started.'),
        );

        $this->assertInstanceOf(AbstractDomainException::class, $exception);
        $this->assertSame('Session 42 could not be read: connection reset.', $exception->getMessage());
        $this->assertSame('The payment could not be started.', $exception->getLocalizedMessage()->getDefault());
    }

    public function testTheTechnicalMessageStandsInWhenNoLocalizedOneIsGiven(): void
    {
        $exception = new ExpressCheckoutException('Session 42 could not be read.');

        $this->assertSame('Session 42 could not be read.', $exception->getLocalizedMessage()->getDefault());
    }

    public function testItKeepsTheUnderlyingFailure(): void
    {
        $previous = new \RuntimeException('cURL error 28', 28);

        $exception = new ExpressCheckoutException('Session 42 could not be read.', null, $previous);

        $this->assertSame($previous, $exception->getPrevious());
        $this->assertSame(28, $exception->getCode());
    }
}
