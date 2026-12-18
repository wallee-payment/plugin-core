<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Transaction;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Token\Exception\MissingTokenException;
use Wallee\PluginCore\Token\State as TokenState;
use Wallee\PluginCore\Token\Token;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\RecurringTransactionGatewayInterface;
use Wallee\PluginCore\Transaction\RecurringTransactionService;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionService;

class RecurringTransactionServiceTest extends TestCase
{
    private MockObject|RecurringTransactionGatewayInterface $gateway;
    private MockObject|LoggerInterface $logger;
    private RecurringTransactionService $service;
    private MockObject|TransactionService $transactionService;

    protected function setUp(): void
    {
        $this->transactionService = $this->createMock(TransactionService::class);
        $this->gateway = $this->createMock(RecurringTransactionGatewayInterface::class);
        // The renewal marker is added with withHeader(); these tests run on the same mocks.
        $this->transactionService->method('withHeader')->willReturnSelf();
        $this->gateway->method('withHeader')->willReturnSelf();
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->service = new RecurringTransactionService(
            $this->transactionService,
            $this->gateway,
            $this->logger,
        );
    }

    /**
     * Verify that only the calls creating and charging the renewal carry the subscription
     * marker: the original transaction is read without it.
     */
    public function testOnlyTheRenewalCallsCarryTheSubscriptionMarker(): void
    {
        $original = new Transaction();
        $original->id = 456;
        $original->spaceId = 123;
        $original->currency = new CurrencyCode('CHF');
        $original->token = new Token(id: 555, state: TokenState::ACTIVE);
        $original->billingAddress = new Address();
        $renewal = new Transaction();
        $renewal->id = 789;
        $renewal->spaceId = 123;

        $markedTransactionService = $this->createMock(TransactionService::class);
        $markedTransactionService->expects($this->once())->method('createTransaction')->willReturn($renewal);
        $markedGateway = $this->createMock(RecurringTransactionGatewayInterface::class);
        $markedGateway->expects($this->once())->method('processRecurringPayment')->with(123, 789)->willReturn($renewal);

        $transactionService = $this->createMock(TransactionService::class);
        $transactionService->expects($this->once())->method('getTransaction')->with(123, 456)->willReturn($original);
        $transactionService->expects($this->never())->method('createTransaction');
        $transactionService->expects($this->once())->method('withHeader')
            ->with('x-meta-subscription-transaction', '1')->willReturn($markedTransactionService);
        $gateway = $this->createMock(RecurringTransactionGatewayInterface::class);
        $gateway->expects($this->never())->method('processRecurringPayment');
        $gateway->expects($this->once())->method('withHeader')
            ->with('x-meta-subscription-transaction', '1')->willReturn($markedGateway);

        $service = new RecurringTransactionService($transactionService, $gateway, $this->createMock(LoggerInterface::class));

        $this->assertSame($renewal, $service->processRecurringPayment(123, 456));
    }

    /**
     * Verify that a successful recurring payment copies the context, creates a new transaction,
     * and processes it via the recurring payment gateway.
     */
    public function testProcessRecurringPayment(): void
    {
        $spaceId = 123;
        $transactionId = 456;
        $newTransactionId = 789;

        $originalTransaction = new Transaction();
        $originalTransaction->id = $transactionId;
        $originalTransaction->spaceId = $spaceId;
        $originalTransaction->merchantReference = 'ORD-001';
        $originalTransaction->customerId = 'CUST-001';
        $originalTransaction->currency = new CurrencyCode('USD');

        $token = new Token(id: 555, state: TokenState::ACTIVE);
        $originalTransaction->token = $token;

        $address = new Address();
        $address->city = 'City';
        $originalTransaction->billingAddress = $address;

        $newTransaction = new Transaction();
        $newTransaction->id = $newTransactionId;
        $newTransaction->spaceId = $spaceId;

        $this->transactionService->expects($this->once())
            ->method('getTransaction')
            ->with($spaceId, $transactionId)
            ->willReturn($originalTransaction);

        $this->transactionService->expects($this->once())
            ->method('createTransaction')
            ->with($this->callback(function (TransactionContext $context) use ($spaceId, $token, $address) {
                return $context->spaceId === $spaceId
                    && $context->merchantReference === 'ORD-001_R'
                    && $context->customerId === 'CUST-001'
                    && $context->currencyCode->value === 'USD'
                    && $context->token === $token
                    && $context->billingAddress === $address;
            }))
            ->willReturn($newTransaction);

        $this->gateway->expects($this->once())
            ->method('processRecurringPayment')
            ->with($spaceId, $newTransactionId)
            ->willReturn($newTransaction);

        $result = $this->service->processRecurringPayment($spaceId, $transactionId);

        $this->assertSame($newTransaction, $result);
    }

    /**
     * Verify that processing a recurring payment throws an exception when the
     * transaction has a token but is missing a billing address, which is required
     * for taxing and billing purposes.
     */
    public function testProcessRecurringPaymentThrowsWhenBillingAddressMissing(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $originalTransaction = new Transaction();
        $originalTransaction->id = $transactionId;
        $originalTransaction->spaceId = $spaceId;

        $token = new Token(id: 555, state: TokenState::ACTIVE);
        $originalTransaction->token = $token;
        $originalTransaction->billingAddress = null;

        $this->transactionService->expects($this->once())
            ->method('getTransaction')
            ->with($spaceId, $transactionId)
            ->willReturn($originalTransaction);

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage("Transaction $transactionId has no billing address.");

        $this->service->processRecurringPayment($spaceId, $transactionId);
    }

    /**
     * Verify that processing a recurring payment throws an exception when the
     * transaction does not have an associated token.
     */
    public function testProcessRecurringPaymentThrowsWhenTokenMissing(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        $originalTransaction = new Transaction();
        $originalTransaction->id = $transactionId;
        $originalTransaction->spaceId = $spaceId;
        $originalTransaction->token = null;

        $this->transactionService->expects($this->once())
            ->method('getTransaction')
            ->with($spaceId, $transactionId)
            ->willReturn($originalTransaction);

        $this->expectException(MissingTokenException::class);
        $this->expectExceptionMessage(
            "Transaction $transactionId has no token. "
            . "The original transaction must be created with a tokenization mode, such as FORCE_CREATION, "
            . "to enable recurring payments.",
        );

        $this->service->processRecurringPayment($spaceId, $transactionId);
    }
}
