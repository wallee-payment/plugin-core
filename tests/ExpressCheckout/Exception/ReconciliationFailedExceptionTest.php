<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout\Exception;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\ReconciliationFailedException;
use Wallee\PluginCore\Localization\LocalizedString;

class ReconciliationFailedExceptionTest extends TestCase
{
    /**
     * A bare failure would tell a shop that reconciliation failed, not what failed — leaving it
     * unable to tell a moved shipping cost apart from a wrong currency.
     */
    public function testItCarriesTheStructuredDetailOfTheMismatch(): void
    {
        $exception = new ReconciliationFailedException('grandTotal', '32.50', '20.00');

        $this->assertInstanceOf(ExpressCheckoutException::class, $exception);
        $this->assertSame('grandTotal', $exception->check);
        $this->assertSame('32.50', $exception->expected);
        $this->assertSame('20.00', $exception->actual);
    }

    public function testTheTechnicalMessageNamesTheCheckAndBothValues(): void
    {
        $exception = new ReconciliationFailedException('currency', 'EUR', 'CHF');

        $this->assertSame(
            'Express Checkout reconciliation failed on currency: expected EUR, session reported CHF.',
            $exception->getMessage(),
        );
    }

    public function testItDefaultsToACustomerSafeMessage(): void
    {
        $exception = new ReconciliationFailedException('grandTotal', '32.50', '20.00');

        $this->assertSame(
            'The order total changed while the payment was being approved.',
            $exception->getLocalizedMessage()->getDefault(),
        );
    }

    public function testTheLocalizedMessageCanBeReplaced(): void
    {
        $exception = new ReconciliationFailedException(
            'grandTotal',
            '32.50',
            '20.00',
            new LocalizedString('Your basket changed. Please check it and try again.'),
        );

        $this->assertSame(
            'Your basket changed. Please check it and try again.',
            $exception->getLocalizedMessage()->getDefault(),
        );
    }

    public function testItKeepsTheUnderlyingFailure(): void
    {
        $previous = new \RuntimeException('rounding helper blew up');

        $exception = new ReconciliationFailedException('grandTotal', '32.50', '20.00', null, $previous);

        $this->assertSame($previous, $exception->getPrevious());
    }
}
