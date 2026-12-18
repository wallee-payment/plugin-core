<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Transaction\Completion;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Transaction\Completion\CaptureRequest;
use Wallee\PluginCore\Transaction\Completion\State;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletion;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletionCollection;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletionGatewayInterface;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletionService;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\State as TransactionState;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\Void\TransactionVoid;
use Wallee\PluginCore\Transaction\Void\TransactionVoidCollection;

class TransactionCompletionServiceTest extends TestCase
{
    private const COMPLETION_ID = 999;
    private const SPACE_ID = 42;
    private const TRANSACTION_ID = 1234;

    private MockObject|TransactionCompletionGatewayInterface $gateway;
    private TransactionCompletionService $service;

    /**
     * A capture line item carries only what the capture endpoint transmits:
     * uniqueId, quantity and amount. Name, sku and taxes are deliberately unset.
     */
    private function makeCaptureRequest(): CaptureRequest
    {
        $item = new LineItem();
        $item->uniqueId = 'sku-123';
        $item->quantity = 1.0;
        $item->amountIncludingTax = 25.00;

        return new CaptureRequest(
            lineItems: new LineItemCollection($item),
            isFinal: false,
            externalId: 'capture-1234-shipment-1',
        );
    }

    /**
     * The service logs $id and $state on success, so a completion fixture must
     * have both set — the gateway's mapper always populates them.
     */
    private function makeCompletion(): TransactionCompletion
    {
        $completion = new TransactionCompletion();
        $completion->id = self::COMPLETION_ID;
        $completion->linkedTransactionId = self::TRANSACTION_ID;
        $completion->state = State::SUCCESSFUL;
        $completion->externalId = 'capture-1234-shipment-1';

        return $completion;
    }

    protected function setUp(): void
    {
        $this->gateway = $this->createMock(TransactionCompletionGatewayInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $this->service = new TransactionCompletionService($this->gateway, $logger);
    }

    public function testAFailedFullCaptureIsNotLookedUp(): void
    {
        $this->gateway->method('capture')->willThrowException(new \RuntimeException('declined'));
        $this->gateway->expects($this->never())->method('findByTransaction');

        $this->expectException(TransactionException::class);

        $this->service->capture(self::SPACE_ID, self::TRANSACTION_ID);
    }

    public function testAFullCaptureReturnsAnEarlierCapture(): void
    {
        // A full capture carries no external ID, so whatever the API returns is
        // the capture that applies.
        $earlier = $this->makeCompletion();
        $earlier->externalId = 'capture-1234-shipment-0';
        $this->gateway->method('capture')->willReturn($earlier);

        $this->assertSame($earlier, $this->service->capture(self::SPACE_ID, self::TRANSACTION_ID));
    }

    public function testCanCompleteIsFalseForEveryNonAuthorizedState(): void
    {
        foreach (TransactionState::cases() as $state) {
            if ($state === TransactionState::AUTHORIZED) {
                continue;
            }

            $transaction = new Transaction();
            $transaction->state = $state;

            $this->assertFalse(
                $this->service->canComplete($transaction),
                "Expected {$state->value} to disallow completion.",
            );
        }
    }

    public function testCanCompleteIsFalseOnceAlreadyCaptured(): void
    {
        // The final capture moves the transaction out of AUTHORIZED.
        $transaction = new Transaction();
        $transaction->state = TransactionState::COMPLETED;

        $this->assertFalse($this->service->canComplete($transaction));
    }

    public function testCanCompleteIsTrueForAnAuthorizedTransaction(): void
    {
        $transaction = new Transaction();
        $transaction->state = TransactionState::AUTHORIZED;

        $this->assertTrue($this->service->canComplete($transaction));
    }

    public function testCaptureForwardsCaptureRequestToGateway(): void
    {
        $request = $this->makeCaptureRequest();
        $completion = $this->makeCompletion();

        $this->gateway->expects($this->once())
            ->method('capture')
            ->with(self::SPACE_ID, self::TRANSACTION_ID, $this->identicalTo($request))
            ->willReturn($completion);

        $this->assertSame(
            $completion,
            $this->service->capture(self::SPACE_ID, self::TRANSACTION_ID, $request),
        );
    }

    public function testCaptureReturnsTheExistingCaptureWhenARetryIsRejected(): void
    {
        // A retry of a capture that already succeeded can be rejected because the
        // transaction is no longer authorized; the capture exists all the same.
        $existing = $this->makeCompletion();
        $other = $this->makeCompletion();
        $other->id = 1;
        $other->externalId = 'capture-1234-shipment-0';

        $this->gateway->method('capture')->willThrowException(new \RuntimeException('not authorized'));
        $this->gateway->expects($this->once())
            ->method('findByTransaction')
            ->with(self::SPACE_ID, self::TRANSACTION_ID)
            ->willReturn(new TransactionCompletionCollection($other, $existing));

        $this->assertSame(
            $existing,
            $this->service->capture(self::SPACE_ID, self::TRANSACTION_ID, $this->makeCaptureRequest()),
        );
    }

    public function testCaptureThrowsTheCaptureErrorWhenTheLookupFailsToo(): void
    {
        $this->gateway->method('capture')->willThrowException(new \RuntimeException('declined'));
        $this->gateway->method('findByTransaction')->willThrowException(new \RuntimeException('lookup down'));

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('declined');

        $this->service->capture(self::SPACE_ID, self::TRANSACTION_ID, $this->makeCaptureRequest());
    }

    public function testCaptureThrowsWhenAPartialCaptureIsAnsweredWithAnEarlierCapture(): void
    {
        // The API answers a capture of an already captured transaction with the
        // earlier capture: nothing was captured for this request.
        $earlier = $this->makeCompletion();
        $earlier->externalId = 'capture-1234-shipment-0';
        $this->gateway->method('capture')->willReturn($earlier);

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('already been captured by completion ' . self::COMPLETION_ID);

        $this->service->capture(self::SPACE_ID, self::TRANSACTION_ID, $this->makeCaptureRequest());
    }

    public function testCaptureThrowsWhenItFailsAndNoCaptureHasItsExternalId(): void
    {
        $this->gateway->method('capture')->willThrowException(new \RuntimeException('declined'));
        $this->gateway->method('findByTransaction')->willReturn(new TransactionCompletionCollection());

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('declined');

        $this->service->capture(self::SPACE_ID, self::TRANSACTION_ID, $this->makeCaptureRequest());
    }

    public function testCaptureWithoutRequestPassesNullForAFullCapture(): void
    {
        $completion = $this->makeCompletion();

        $this->gateway->expects($this->once())
            ->method('capture')
            ->with(self::SPACE_ID, self::TRANSACTION_ID, null)
            ->willReturn($completion);

        $this->assertSame($completion, $this->service->capture(self::SPACE_ID, self::TRANSACTION_ID));
    }

    public function testFindDelegatesToGateway(): void
    {
        $completion = $this->makeCompletion();

        $this->gateway->expects($this->once())
            ->method('find')
            ->with(self::SPACE_ID, self::COMPLETION_ID)
            ->willReturn($completion);

        $this->assertSame($completion, $this->service->find(self::SPACE_ID, self::COMPLETION_ID));
    }

    public function testFindReturnsNullWhenTheCompletionDoesNotExist(): void
    {
        $this->gateway->expects($this->once())
            ->method('find')
            ->with(self::SPACE_ID, self::COMPLETION_ID)
            ->willReturn(null);

        $this->assertNull($this->service->find(self::SPACE_ID, self::COMPLETION_ID));
    }

    public function testGetCompletionsDelegatesToGateway(): void
    {
        $completions = new TransactionCompletionCollection($this->makeCompletion());

        $this->gateway->expects($this->once())
            ->method('findByTransaction')
            ->with(self::SPACE_ID, self::TRANSACTION_ID)
            ->willReturn($completions);

        $this->assertSame($completions, $this->service->getCompletions(self::SPACE_ID, self::TRANSACTION_ID));
    }

    public function testGetDelegatesToGateway(): void
    {
        $completion = $this->makeCompletion();

        $this->gateway->expects($this->once())
            ->method('get')
            ->with(self::SPACE_ID, self::COMPLETION_ID)
            ->willReturn($completion);

        $this->assertSame($completion, $this->service->get(self::SPACE_ID, self::COMPLETION_ID));
    }

    public function testGetVoidsDelegatesToGateway(): void
    {
        $voids = new TransactionVoidCollection(new TransactionVoid());

        $this->gateway->expects($this->once())
            ->method('findVoidsByTransaction')
            ->with(self::SPACE_ID, self::TRANSACTION_ID)
            ->willReturn($voids);

        $this->assertSame($voids, $this->service->getVoids(self::SPACE_ID, self::TRANSACTION_ID));
    }
}
