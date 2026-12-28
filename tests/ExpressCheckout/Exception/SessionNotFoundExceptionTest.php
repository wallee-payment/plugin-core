<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout\Exception;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\Localization\LocalizedString;

class SessionNotFoundExceptionTest extends TestCase
{
    private const UUID = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';

    public function testItKeepsTheUuidThatCouldNotBeResolved(): void
    {
        $uuid = SessionUuid::fromString(self::UUID);

        $exception = new SessionNotFoundException($uuid);

        $this->assertInstanceOf(ExpressCheckoutException::class, $exception);
        $this->assertSame($uuid, $exception->sessionUuid);
    }

    /**
     * A shop plugin that logs exception messages must not write the UUID to its logs: it is the
     * only protection the inbound routes have.
     */
    public function testTheTechnicalMessageDoesNotLeakTheUuid(): void
    {
        $exception = new SessionNotFoundException(SessionUuid::fromString(self::UUID));

        $this->assertSame('No Express Checkout session is known for the UUID in the request.', $exception->getMessage());
        $this->assertStringNotContainsString(self::UUID, $exception->getMessage());
    }

    /**
     * The customer-facing message must not carry the UUID: it is the only protection the callback
     * route has, and this message may be rendered.
     */
    public function testTheLocalizedMessageDoesNotLeakTheUuid(): void
    {
        $exception = new SessionNotFoundException(SessionUuid::fromString(self::UUID));

        $localized = $exception->getLocalizedMessage()->getDefault();

        $this->assertSame('This checkout session is no longer available.', $localized);
        $this->assertStringNotContainsString(self::UUID, $localized);
    }

    public function testTheLocalizedMessageCanBeReplaced(): void
    {
        $exception = new SessionNotFoundException(
            SessionUuid::fromString(self::UUID),
            new LocalizedString('Please start the checkout again.'),
        );

        $this->assertSame('Please start the checkout again.', $exception->getLocalizedMessage()->getDefault());
    }

    public function testItKeepsTheUnderlyingFailure(): void
    {
        $previous = new \RuntimeException('storage unreachable');

        $exception = new SessionNotFoundException(SessionUuid::fromString(self::UUID), null, $previous);

        $this->assertSame($previous, $exception->getPrevious());
    }
}
