<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Transaction;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\Exception\LineItemConsistencyException;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethod;
use Wallee\PluginCore\PaymentMethod\PaymentMethodCollection;
use Wallee\PluginCore\PaymentMethod\PaymentMethodSorting;
use Wallee\PluginCore\PaymentMethod\State as PaymentMethodState;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\Exception\TransactionNotConfirmableException;
use Wallee\PluginCore\Transaction\LineItemVersion\State as LineItemVersionState;
use Wallee\PluginCore\Transaction\LineItemVersion\TransactionLineItemVersion;
use Wallee\PluginCore\Transaction\PaymentUrl;
use Wallee\PluginCore\Transaction\State;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionCollection;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionGatewayInterface;
use Wallee\PluginCore\Transaction\TransactionPersistenceInterface;
use Wallee\PluginCore\Transaction\TransactionSearchCriteria;
use Wallee\PluginCore\Transaction\TransactionService;

class TransactionServiceTest extends TestCase
{
    private MockObject|LineItemConsistencyService $consistencyService;
    private MockObject|TransactionGatewayInterface $gateway;
    private MockObject|LoggerInterface $logger;
    private MockObject|TransactionPersistenceInterface $persistence;
    private TransactionService $service;
    private MockObject|Settings $settings;

    protected function setUp(): void
    {
        $this->gateway = $this->createMock(TransactionGatewayInterface::class);
        $this->consistencyService = $this->createMock(LineItemConsistencyService::class);
        $this->settings = $this->createMock(Settings::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->persistence = $this->createMock(TransactionPersistenceInterface::class);

        $this->consistencyService->method('ensureConsistency')
            ->willReturnCallback(fn (array $items): LineItemCollection => new LineItemCollection(...$items));

        $this->service = new TransactionService(
            $this->gateway,
            $this->consistencyService,
            $this->settings,
            $this->logger,
        );
    }

    public function testCreateSendsUniqueLineItemIds(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->merchantReference = 'ORDER-1';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = 30.00;
        $tshirt = new LineItem();
        $tshirt->uniqueId = 'TSHIRT-RED';
        $gift = new LineItem();
        $gift->uniqueId = 'TSHIRT-RED';
        $context->lineItems = new LineItemCollection($tshirt, $gift);

        $created = new Transaction();
        $created->id = 100;
        $created->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('create')
            ->with($this->callback(static fn (TransactionContext $sent): bool => array_map(
                static fn (LineItem $item): string => $item->uniqueId,
                $sent->lineItems->all(),
            ) === ['TSHIRT-RED', 'TSHIRT-RED-2']))
            ->willReturn($created);

        $this->service->createTransaction($context);

        $this->assertSame('TSHIRT-RED', $gift->uniqueId, "The shop's own line item is not modified.");
    }

    public function testCreateNewTransactionPersistsId(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->merchantReference = 'ORDER-1';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = 100.00;

        $this->consistencyService->method('ensureConsistency')
            ->willReturnCallback(fn (array $items): LineItemCollection => new LineItemCollection(...$items));

        $transaction = new Transaction();
        $transaction->id = 100;
        $transaction->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('create')
            ->with($context)
            ->willReturn($transaction);

        $this->persistence->expects($this->once())
            ->method('persist')
            ->with(100);

        $this->service->upsert($context, $this->persistence);
    }

    public function testCreateTransactionAllowsZeroTotal(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->merchantReference = 'ZERO-TOTAL';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = 0.00;
        $context->lineItems = new LineItemCollection();

        $this->consistencyService->method('ensureConsistency')
            ->willReturnCallback(fn (array $items): LineItemCollection => new LineItemCollection(...$items));

        // Expect delegating to gateway instead of throwing exception
        $expectedTx = new Transaction();
        $expectedTx->id = 100;
        $expectedTx->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('create')
            ->with($context)
            ->willReturn($expectedTx);

        $result = $this->service->createTransaction($context);
        $this->assertEquals(100, $result->id);
    }

    public function testCreateWithNegativeTotalAutoFix(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->merchantReference = 'AUTO-FIX';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = -50.00; // Total 100 - 150 = -50

        $item1 = new LineItem();
        $item1->uniqueId = 'product';
        $item1->amountIncludingTax = 100.00;
        $item1->type = LineItem::TYPE_PRODUCT;

        $item2 = new LineItem();
        $item2->uniqueId = 'discount';
        $item2->amountIncludingTax = -150.00;
        $item2->type = LineItem::TYPE_DISCOUNT;

        $context->lineItems = new LineItemCollection($item1, $item2);

        // Mock sanitization: 100, -150 -> 100, -100
        $sanitizedItem1 = clone $item1;
        $sanitizedItem2 = clone $item2;
        $sanitizedItem2->amountIncludingTax = -100.00;

        $this->consistencyService->expects($this->once())
            ->method('sanitizeNegativeLineItems')
            ->with($context->lineItems->all(), $context->currencyCode)
            ->willReturn(new LineItemCollection($sanitizedItem1, $sanitizedItem2, ), );

        // Mock consistency check: 0.00 total
        $this->consistencyService->expects($this->once())
            ->method('ensureConsistency')
            ->with(
                $this->anything(),
                0.00,
                'CHF',
                1,
                null,
            )
            ->willReturnCallback(fn (array $items): LineItemCollection => new LineItemCollection(...$items));

        $transaction = new Transaction();
        $transaction->id = 777;
        $transaction->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('create')
            ->willReturn($transaction);

        $result = $this->service->createTransaction($context);

        $this->assertEquals(777, $result->id);
        $this->assertEquals(0.00, $context->expectedGrandTotal);
        $this->assertEquals(-100.00, $context->lineItems->all()[1]->amountIncludingTax);
    }

    public function testGetAvailablePaymentMethodsSortsByName(): void
    {
        $spaceId = 123;
        $transactionId = 456;

        // Same sortOrder, different names — tie-breaker should sort alphabetically
        $methodA = new PaymentMethod(
            id: 1,
            spaceId: $spaceId,
            state: PaymentMethodState::ACTIVE,
            title: new LocalizedString(['en-US' => 'Zeus Payment']),
            description: new LocalizedString(['en-US' => 'Desc']),
            sortOrder: 1,
            imageUrl: null,
        );

        $methodB = new PaymentMethod(
            id: 2,
            spaceId: $spaceId,
            state: PaymentMethodState::ACTIVE,
            title: new LocalizedString(['en-US' => 'Apollo Payment']),
            description: new LocalizedString(['en-US' => 'Desc']),
            sortOrder: 1,
            imageUrl: null,
        );

        // Different sortOrder — primary sort should win regardless of name
        $methodC = new PaymentMethod(
            id: 3,
            spaceId: $spaceId,
            state: PaymentMethodState::ACTIVE,
            title: new LocalizedString(['en-US' => 'AAA First Alphabetically']),
            description: new LocalizedString(null),
            sortOrder: 99,
            imageUrl: null,
        );

        // Gateway returns unsorted
        $this->gateway->method('getAvailablePaymentMethods')
            ->willReturn(new PaymentMethodCollection($methodC, $methodA, $methodB, ), );

        // Default (No Sort) — preserves gateway order
        $default = $this->service->getAvailablePaymentMethods($spaceId, $transactionId, PaymentMethodSorting::DEFAULT, )->all();
        $this->assertSame($methodC, $default[0], );
        $this->assertSame($methodA, $default[1], );
        $this->assertSame($methodB, $default[2], );

        // Sorted by Name — primary: sortOrder, secondary: alphabetical title
        $sorted = $this->service->getAvailablePaymentMethods($spaceId, $transactionId, PaymentMethodSorting::NAME, )->all();
        $this->assertSame($methodB, $sorted[0], ); // sortOrder=1, "Apollo"
        $this->assertSame($methodA, $sorted[1], ); // sortOrder=1, "Zeus"
        $this->assertSame($methodC, $sorted[2], ); // sortOrder=99, despite alphabetically first
    }

    public function testGetPaymentUrlDelegatesToGateway(): void
    {
        $spaceId = 1;
        $txId = 999;
        $paymentUrl = new PaymentUrl("http://example.com");

        $this->gateway->expects($this->once())
            ->method('getPaymentUrl')
            ->with($spaceId, $txId)
            ->willReturn($paymentUrl);

        $result = $this->service->getPaymentUrl($spaceId, $txId);
        $this->assertSame($paymentUrl, $result);
        $this->assertSame("http://example.com", $result->value);
    }

    public function testGetTransactionDelegatesToGateway(): void
    {
        $spaceId = 1;
        $txId = 999;
        $expectedTx = new Transaction();
        $expectedTx->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('get')
            ->with($spaceId, $txId)
            ->willReturn($expectedTx);

        $this->assertSame($expectedTx, $this->service->getTransaction($spaceId, $txId));
    }

    public function testFindTransactionReturnsTransactionWhenItExists(): void
    {
        $expectedTx = new Transaction();
        $expectedTx->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('find')
            ->with(1, 999)
            ->willReturn($expectedTx);

        $this->assertSame($expectedTx, $this->service->findTransaction(1, 999));
    }

    public function testFindTransactionReturnsNullWhenItDoesNotExist(): void
    {
        $this->gateway->expects($this->once())
            ->method('find')
            ->with(1, 999)
            ->willReturn(null);

        $this->assertNull($this->service->findTransaction(1, 999));
    }

    public function testFindTransactionPropagatesGatewayFailure(): void
    {
        $failure = $this->retryableFailure();
        $this->gateway->method('find')->willThrowException($failure);

        $this->expectExceptionObject($failure);
        $this->service->findTransaction(1, 999);
    }

    public function testSearchTransactionsDelegatesToGateway(): void
    {
        $spaceId = 123;
        $criteria = new TransactionSearchCriteria();
        $tx = new Transaction();
        $tx->state = State::PENDING;
        $expectedResults = new TransactionCollection($tx, );

        $this->gateway->expects($this->once())
            ->method('search')
            ->with($spaceId, $criteria)
            ->willReturn($expectedResults);

        $this->assertSame($expectedResults, $this->service->searchTransactions($spaceId, $criteria, ), );
    }

    public function testUpdateExistingTransactionDoesNotPersist(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = 0.0;

        // Mock Find (Return Domain Object)
        $domainTx = new Transaction();
        $domainTx->id = 123;
        $domainTx->version = 5;
        $domainTx->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('find')
            ->willReturn($domainTx);

        // Mock Update (Pass ID 123, Version 5)
        $updateResult = new Transaction();
        $updateResult->id = 123;
        $updateResult->version = 6;
        $updateResult->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('update')
            ->with($this->callback(static fn (Transaction $read): bool => $read->id === 123 && $read->version === 5), $context)
            ->willReturn($updateResult);

        $this->persistence->expects($this->never())->method('persist');

        $result = $this->service->upsert($context, $this->persistence);

        $this->assertEquals(123, $result->id);
    }

    public function testUpdateFailureFallsBackToCreate(): void
    {
        // Setup a FULLY valid Context
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->merchantReference = 'TEST-FALLBACK';
        $context->expectedGrandTotal = 100.00;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->language = 'en-US';
        $context->customerId = 'TEST-CUST-1';
        $context->lineItems = new LineItemCollection();
        $context->successUrl = new Url('https://example.com/success');
        $context->failedUrl = new Url('https://example.com/fail');

        $context->billingAddress = new Address();
        $context->billingPersonalDetails = new PersonalDetails(familyName: 'User', givenName: 'Test');

        // Mock Find
        $domainTx = new Transaction();
        $domainTx->id = 123;
        $domainTx->version = 1;
        $domainTx->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('find')
            ->with(1, 123)
            ->willReturn($domainTx);

        // Mock Update (FAILURE)
        $this->gateway->expects($this->once())
            ->method('update')
            ->with($this->callback(static fn (Transaction $read): bool => $read->id === 123 && $read->version === 1), $context)
            ->willThrowException(new \Exception("Update failed"));

        // Mock Create (Fallback)
        $fallbackResult = new Transaction();
        $fallbackResult->id = 999;
        $fallbackResult->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('create')
            ->with($context)
            ->willReturn($fallbackResult);

        // Expect Persistence (New ID)
        $this->persistence->expects($this->once())
            ->method('persist')
            ->with(999);

        // Execute
        $result = $this->service->upsert($context, $this->persistence);

        // Assert
        $this->assertEquals(999, $result->id);
    }

    public function testUpsertWithNegativeTotalAutoFix(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = -20.00;

        $item1 = new LineItem();
        $item1->uniqueId = 'product';
        $item1->amountIncludingTax = 80.00;
        $item1->type = LineItem::TYPE_PRODUCT;

        $item2 = new LineItem();
        $item2->uniqueId = 'discount';
        $item2->amountIncludingTax = -100.00;
        $item2->type = LineItem::TYPE_DISCOUNT;

        $context->lineItems = new LineItemCollection($item1, $item2);

        $existing = new Transaction();
        $existing->id = 123;
        $existing->version = 1;
        $existing->state = State::PENDING;

        $this->gateway->method('find')->willReturn($existing);

        // Expect sanitization
        $this->consistencyService->expects($this->once())
            ->method('sanitizeNegativeLineItems')
            ->willReturn($context->lineItems); // Just return same for simplicity in mock

        $this->gateway->expects($this->once())
            ->method('update')
            ->willReturn($existing);

        $persistenceMock = $this->createMock(TransactionPersistenceInterface::class);

        $this->service->upsert($context, $persistenceMock);

        $this->assertEquals(0.00, $context->expectedGrandTotal);
    }

    public function testRetryableUpdateFailureIsRetriedInsteadOfCreatingNewTransaction(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = 0.0;

        $transactionA = $this->pendingTransaction(5);
        $transactionB = $this->pendingTransaction(6);
        $transactionC = $this->pendingTransaction(7);

        $failure = (new TransactionException(
            '[409] The request conflicts with another request.',
            new LocalizedString('The request conflicts with another request.'),
        ))->withConflict();

        $this->gateway->expects($this->exactly(2))
            ->method('find')
            ->willReturnOnConsecutiveCalls($transactionA, $transactionB);

        $sentVersions = [];
        $this->gateway->expects($this->exactly(2))
            ->method('update')
            ->willReturnCallback(function (Transaction $read) use (&$sentVersions, $failure, $transactionC): Transaction {
                $sentVersions[] = $read->version;
                if (count($sentVersions) === 1) {
                    throw $failure;
                }
                return $transactionC;
            });

        $this->gateway->expects($this->never())->method('create');
        $this->persistence->expects($this->never())->method('persist');

        $result = $this->serviceWithoutRetryDelay()->upsert($context, $this->persistence);

        $this->assertSame([5, 6], $sentVersions);
        $this->assertSame(123, $result->id);
    }

    public function testRetryableUpdateFailureOnEveryAttemptKeepsExistingTransaction(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = 0.0;

        $transaction = $this->pendingTransaction(5);

        $failure = (new TransactionException(
            '[409] The request conflicts with another request.',
            new LocalizedString('The request conflicts with another request.'),
        ))->withConflict();

        $this->gateway->expects($this->exactly(5))
            ->method('find')
            ->willReturn($transaction);
        $this->gateway->expects($this->exactly(5))
            ->method('update')
            ->willThrowException($failure);

        $this->gateway->expects($this->never())->method('create');
        $this->persistence->expects($this->never())->method('persist');

        $result = $this->serviceWithoutRetryDelay()->upsert($context, $this->persistence);

        $this->assertSame(123, $result->id);
    }

    public function testNonRetryableUpdateFailureFallsBackToCreateWithoutRetrying(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->merchantReference = 'TEST-NON-RETRYABLE';
        $context->expectedGrandTotal = 100.00;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->language = 'en-US';
        $context->customerId = 'TEST-CUST-1';
        $context->lineItems = new LineItemCollection();
        $context->successUrl = new Url('https://example.com/success');
        $context->failedUrl = new Url('https://example.com/fail');
        $context->billingAddress = new Address();
        $context->billingPersonalDetails = new PersonalDetails(familyName: 'User', givenName: 'Test');

        // A domain exception that is not marked retryable: retrying would only repeat the rejection.
        $failure = new TransactionException(
            '[400] The request was rejected.',
            new LocalizedString('The request was rejected.'),
        );

        $this->gateway->expects($this->once())
            ->method('find')
            ->willReturn($this->pendingTransaction(5));
        $this->gateway->expects($this->once())
            ->method('update')
            ->willThrowException($failure);

        $created = new Transaction();
        $created->id = 999;
        $created->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('create')
            ->willReturn($created);
        $this->persistence->expects($this->once())
            ->method('persist')
            ->with(999);

        $result = $this->serviceWithoutRetryDelay()->upsert($context, $this->persistence);

        $this->assertSame(999, $result->id);
    }

    public function testTransactionLeavingPendingBetweenAttemptsFallsBackToCreate(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->merchantReference = 'TEST-NO-LONGER-PENDING';
        $context->expectedGrandTotal = 100.00;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->language = 'en-US';
        $context->customerId = 'TEST-CUST-1';
        $context->lineItems = new LineItemCollection();
        $context->successUrl = new Url('https://example.com/success');
        $context->failedUrl = new Url('https://example.com/fail');
        $context->billingAddress = new Address();
        $context->billingPersonalDetails = new PersonalDetails(familyName: 'User', givenName: 'Test');

        $conflict = (new TransactionException(
            '[409] The request conflicts with another request.',
            new LocalizedString('The request conflicts with another request.'),
        ))->withConflict();

        // The first attempt conflicts; by the second read another request has confirmed the transaction.
        $confirmed = $this->pendingTransaction(6);
        $confirmed->state = State::CONFIRMED;

        $this->gateway->expects($this->exactly(2))
            ->method('find')
            ->willReturnOnConsecutiveCalls($this->pendingTransaction(5), $confirmed);
        $this->gateway->expects($this->once())
            ->method('update')
            ->willThrowException($conflict);

        $created = new Transaction();
        $created->id = 999;
        $created->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('create')
            ->willReturn($created);
        $this->persistence->expects($this->once())
            ->method('persist')
            ->with(999);

        $result = $this->serviceWithoutRetryDelay()->upsert($context, $this->persistence);

        $this->assertSame(999, $result->id);
    }

    public function testRetryableFailureThatIsNotAConflictIsNotRetried(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->merchantReference = 'TEST-CONNECTION-FAILURE';
        $context->expectedGrandTotal = 100.00;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->language = 'en-US';
        $context->customerId = 'TEST-CUST-1';
        $context->lineItems = new LineItemCollection();
        $context->successUrl = new Url('https://example.com/success');
        $context->failedUrl = new Url('https://example.com/fail');
        $context->billingAddress = new Address();
        $context->billingPersonalDetails = new PersonalDetails(familyName: 'User', givenName: 'Test');

        // A lost connection is retryable in general, but says nothing about the transaction itself.
        $failure = (new TransactionException(
            'Operation patchPaymentTransactionsId failed: connection refused.',
            new LocalizedString('Unable to update transaction.'),
        ))->withRetryable(true);

        $this->gateway->expects($this->once())
            ->method('find')
            ->willReturn($this->pendingTransaction(5));
        $this->gateway->expects($this->once())
            ->method('update')
            ->willThrowException($failure);

        $created = new Transaction();
        $created->id = 999;
        $created->state = State::PENDING;

        $this->gateway->expects($this->once())
            ->method('create')
            ->willReturn($created);
        $this->persistence->expects($this->once())
            ->method('persist')
            ->with(999);

        $result = $this->serviceWithoutRetryDelay()->upsert($context, $this->persistence);

        $this->assertSame(999, $result->id);
    }

    private function transactionInState(State $state, int $version = 5): Transaction
    {
        $transaction = $this->pendingTransaction($version);
        $transaction->state = $state;

        return $transaction;
    }

    private function retryableFailure(string $message = 'Connection lost.'): TransactionException
    {
        return (new TransactionException($message, new LocalizedString($message)))->withRetryable(true);
    }

    public function testConfirmTransactionReturnsAnAlreadyConfirmedTransactionWithoutConfirmingAgain(): void
    {
        $confirmed = $this->transactionInState(State::CONFIRMED);

        $this->gateway->expects($this->once())->method('get')->with(1, 123)->willReturn($confirmed);
        $this->gateway->expects($this->never())->method('confirm');

        $this->assertSame($confirmed, $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123));
    }

    public function testConfirmTransactionRejectsATransactionThatIsNeitherPendingNorConfirmed(): void
    {
        $this->gateway->expects($this->once())->method('get')->willReturn($this->transactionInState(State::FAILED));
        $this->gateway->expects($this->never())->method('confirm');

        try {
            $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123);
            $this->fail('Expected a TransactionNotConfirmableException.');
        } catch (TransactionNotConfirmableException $e) {
            $this->assertSame(State::FAILED, $e->state);
            $this->assertFalse($e->isRetryable());
        }
    }

    public function testConfirmTransactionConfirmsThenReadsAgain(): void
    {
        $final = $this->transactionInState(State::CONFIRMED, 7);
        $calls = [];

        $this->gateway->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(function () use (&$calls, $final): Transaction {
                $calls[] = 'get';

                return count($calls) === 1 ? $this->pendingTransaction(5) : $final;
            });
        $this->gateway->expects($this->once())
            ->method('confirm')
            ->with(1, 123)
            ->willReturnCallback(function () use (&$calls): Transaction {
                $calls[] = 'confirm';

                return $this->transactionInState(State::CONFIRMED, 6);
            });

        $result = $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123);

        $this->assertSame(['get', 'confirm', 'get'], $calls);
        $this->assertSame($final, $result);
    }

    public function testConfirmTransactionRetriesARetryableFailureAfterReadingAgain(): void
    {
        $final = $this->transactionInState(State::CONFIRMED, 7);

        $this->gateway->expects($this->exactly(3))
            ->method('get')
            ->willReturnOnConsecutiveCalls($this->pendingTransaction(5), $this->pendingTransaction(5), $final);
        $this->gateway->expects($this->exactly(2))
            ->method('confirm')
            ->willReturnCallback(function (): Transaction {
                static $calls = 0;
                if (++$calls === 1) {
                    throw $this->retryableFailure('[409] The request conflicts with another request.');
                }

                return $this->transactionInState(State::CONFIRMED, 6);
            });

        $this->assertSame($final, $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123));
    }

    public function testConfirmTransactionRethrowsANonRetryableFailureWithoutFurtherAttempts(): void
    {
        $failure = new TransactionException('Rejected.', new LocalizedString('Rejected.'));

        $this->gateway->expects($this->once())->method('get')->willReturn($this->pendingTransaction(5));
        $this->gateway->expects($this->once())->method('confirm')->willThrowException($failure);

        try {
            $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123);
            $this->fail('Expected the failure to be rethrown.');
        } catch (TransactionException $e) {
            $this->assertSame($failure, $e);
        }
    }

    public function testConfirmTransactionGivesUpAfterThreeRetryableFailuresAndRethrowsTheLastOne(): void
    {
        $failures = [];

        $this->gateway->expects($this->exactly(3))->method('get')->willReturn($this->pendingTransaction(5));
        $this->gateway->expects($this->exactly(3))
            ->method('confirm')
            ->willReturnCallback(function () use (&$failures): Transaction {
                $failures[] = $failure = $this->retryableFailure('Attempt ' . (count($failures) + 1));
                throw $failure;
            });

        try {
            $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123);
            $this->fail('Expected the last failure to be rethrown.');
        } catch (TransactionException $e) {
            $this->assertSame($failures[2], $e);
        }
    }

    public function testConfirmTransactionRejectsATransactionThatLeftPendingDuringARetry(): void
    {
        $this->gateway->method('get')->willReturnOnConsecutiveCalls(
            $this->pendingTransaction(5),
            $this->transactionInState(State::FAILED, 6),
        );
        $this->gateway->expects($this->once())->method('confirm')->willThrowException($this->retryableFailure());

        $this->expectException(TransactionNotConfirmableException::class);

        $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123);
    }

    public function testConfirmTransactionRecoversWhenTheConfirmationWentThroughButItsResponseWasLost(): void
    {
        $confirmed = $this->transactionInState(State::CONFIRMED, 7);

        $this->gateway->method('get')->willReturnOnConsecutiveCalls($this->pendingTransaction(5), $confirmed);
        $this->gateway->expects($this->once())->method('confirm')->willThrowException($this->retryableFailure());

        $this->assertSame($confirmed, $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123));
    }

    public function testConfirmTransactionRetriesAReadThatFailsWithARetryableError(): void
    {
        $confirmed = $this->transactionInState(State::CONFIRMED, 6);

        $this->gateway->method('get')->willReturnCallback(function () use ($confirmed): Transaction {
            static $calls = 0;
            if (++$calls === 1) {
                throw $this->retryableFailure();
            }

            return $confirmed;
        });
        $this->gateway->expects($this->never())->method('confirm');

        $this->assertSame($confirmed, $this->serviceWithoutRetryDelay()->confirmTransaction(1, 123));
    }

    /**
     * @param list<int> $pauses Collects the delays the service asks to pause for.
     */
    private function serviceRecordingPauses(array &$pauses): TransactionService
    {
        return new class ($this->gateway, $this->consistencyService, $this->settings, $this->logger, $pauses) extends TransactionService {
            /**
             * @param list<int> $pauses
             */
            public function __construct(
                TransactionGatewayInterface $gateway,
                LineItemConsistencyService $consistencyService,
                Settings $settings,
                LoggerInterface $logger,
                private array &$pauses,
            ) {
                parent::__construct($gateway, $consistencyService, $settings, $logger);
            }

            protected function pause(int $delayMs): void
            {
                $this->pauses[] = $delayMs;
            }
        };
    }

    public function testUpdateRetriesPauseForARandomTimeAroundTheBaseDelay(): void
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = 0.0;

        $this->gateway->method('find')->willReturn($this->pendingTransaction(5));
        $this->gateway->expects($this->exactly(5))->method('update')->willThrowException(
            (new TransactionException('[409] Conflict.', new LocalizedString('Conflict.')))->withConflict(),
        );

        $pauses = [];
        $this->serviceRecordingPauses($pauses)->upsert($context, $this->persistence);

        $this->assertCount(4, $pauses, 'One pause between each of the five attempts.');
        $this->assertGreaterThan(1, count(array_unique($pauses)), 'The pause should differ between attempts.');
        foreach ($pauses as $pause) {
            $this->assertGreaterThanOrEqual(200, $pause);
            $this->assertLessThanOrEqual(600, $pause);
        }
    }

    public function testConfirmationRetriesPauseForARandomTimeAroundTheBaseDelay(): void
    {
        $this->gateway->method('get')->willReturn($this->pendingTransaction(5));
        $this->gateway->expects($this->exactly(3))->method('confirm')->willThrowException($this->retryableFailure());

        $pauses = [];
        try {
            $this->serviceRecordingPauses($pauses)->confirmTransaction(1, 123);
        } catch (TransactionException) {
        }

        $this->assertCount(2, $pauses, 'One pause between each of the three attempts.');
        foreach ($pauses as $pause) {
            $this->assertGreaterThanOrEqual(200, $pause);
            $this->assertLessThanOrEqual(600, $pause);
        }
    }

    private function pendingTransaction(int $version): Transaction
    {
        $transaction = new Transaction();
        $transaction->id = 123;
        $transaction->version = $version;
        $transaction->state = State::PENDING;

        return $transaction;
    }

    private function serviceWithoutRetryDelay(?LineItemConsistencyService $consistencyService = null): TransactionService
    {
        return new class ($this->gateway, $consistencyService ?? $this->consistencyService, $this->settings, $this->logger) extends TransactionService {
            protected function pause(int $delayMs): void
            {
            }
        };
    }

    public function testUpdateWhoseLineItemsAreACentOffGetsTheAdjustmentLine(): void
    {
        $calls = 0;
        $context = $this->updateContext(expectedGrandTotal: 10.01, itemAmount: 10.00);

        $this->gateway->method('find')->willReturn($this->pendingTransaction(5));
        $sent = null;
        $this->gateway->expects($this->once())->method('update')
            ->willReturnCallback(function (Transaction $read, TransactionContext $context) use (&$sent): Transaction {
                $sent = $context->lineItems->all();
                return $this->pendingTransaction(6);
            });
        $this->gateway->expects($this->never())->method('create');

        $this->serviceWithoutRetryDelay($this->countingConsistencyService($calls))->upsert($context, $this->persistence);

        $this->assertCount(2, $sent);
        $this->assertSame('rounding-adjustment', $sent[1]->uniqueId);
        $this->assertEqualsWithDelta(0.01, $sent[1]->amountIncludingTax, 0.000001);
        $this->assertSame(1, $calls);
    }

    public function testUpdateWhoseLineItemsAreTooFarOffThrowsWithoutFallingBackToCreate(): void
    {
        $calls = 0;
        $context = $this->updateContext(expectedGrandTotal: 10.50, itemAmount: 10.00);

        $this->gateway->expects($this->never())->method('find');
        $this->gateway->expects($this->never())->method('update');
        $this->gateway->expects($this->never())->method('create');
        $this->persistence->expects($this->never())->method('persist');

        try {
            $this->serviceWithoutRetryDelay($this->countingConsistencyService($calls))->upsert($context, $this->persistence);
            $this->fail('An update whose line items are too far off the total must be rejected.');
        } catch (TransactionException $e) {
            $this->assertInstanceOf(LineItemConsistencyException::class, $e->getPrevious());
            $this->assertStringContainsString('exceeds safety threshold', $e->getMessage());
        }

        // The transaction ID is kept: the caller's session still points at its transaction.
        $this->assertSame(123, $context->transactionId);
    }

    public function testUpdateWithNegativeTotalIsSanitisedAndValidated(): void
    {
        $calls = 0;
        $context = $this->updateContext(expectedGrandTotal: -20.00, itemAmount: 80.00);
        $discount = new LineItem();
        $discount->uniqueId = 'discount-1';
        $discount->quantity = 1;
        $discount->type = LineItem::TYPE_DISCOUNT;
        $discount->amountIncludingTax = -100.00;
        $discount->unitPriceIncludingTax = -100.00;
        $context->lineItems = new LineItemCollection(...[...$context->lineItems->all(), $discount]);

        $this->gateway->method('find')->willReturn($this->pendingTransaction(5));
        $sent = null;
        $this->gateway->expects($this->once())->method('update')
            ->willReturnCallback(function (Transaction $read, TransactionContext $context) use (&$sent): Transaction {
                $sent = $context->lineItems->all();
                return $this->pendingTransaction(6);
            });

        $this->serviceWithoutRetryDelay($this->countingConsistencyService($calls))->upsert($context, $this->persistence);

        $this->assertSame(0.0, $context->expectedGrandTotal);
        $this->assertEqualsWithDelta(0.0, array_sum(array_map(fn (LineItem $item): float => $item->amountIncludingTax, $sent)), 0.000001);
        $this->assertNotContains('rounding-adjustment', array_map(fn (LineItem $item): string => $item->uniqueId, $sent));
        $this->assertSame(1, $calls);
    }

    public function testUpdatePreparesTheContextOnceAcrossConflictRetries(): void
    {
        $calls = 0;
        $context = $this->updateContext(expectedGrandTotal: 10.01, itemAmount: 10.00);
        $conflict = (new TransactionException(
            '[409] The request conflicts with another request.',
            new LocalizedString('The request conflicts with another request.'),
        ))->withConflict();

        $this->gateway->method('find')->willReturnOnConsecutiveCalls(
            $this->pendingTransaction(5),
            $this->pendingTransaction(6),
            $this->pendingTransaction(7),
        );
        $adjustmentsPerAttempt = [];
        $this->gateway->expects($this->exactly(3))->method('update')
            ->willReturnCallback(function (Transaction $read, TransactionContext $context) use (&$adjustmentsPerAttempt, $conflict): Transaction {
                $adjustmentsPerAttempt[] = $this->adjustmentLines($context);
                if (count($adjustmentsPerAttempt) < 3) {
                    throw $conflict;
                }
                return $this->pendingTransaction(8);
            });

        $this->serviceWithoutRetryDelay($this->countingConsistencyService($calls))->upsert($context, $this->persistence);

        $this->assertSame([1, 1, 1], $adjustmentsPerAttempt);
        $this->assertSame(1, $calls);
    }

    public function testFallbackToCreateAfterTransactionLeftPendingSendsOneAdjustmentLine(): void
    {
        $calls = 0;
        $context = $this->updateContext(expectedGrandTotal: 10.01, itemAmount: 10.00);

        $this->gateway->method('find')->willReturn($this->transactionInState(State::AUTHORIZED));
        $this->gateway->expects($this->never())->method('update');
        $created = $this->pendingTransaction(1);
        $created->id = 999;
        $adjustments = null;
        $this->gateway->expects($this->once())->method('create')
            ->willReturnCallback(function (TransactionContext $context) use (&$adjustments, $created): Transaction {
                $adjustments = $this->adjustmentLines($context);
                return $created;
            });
        $this->persistence->expects($this->once())->method('persist')->with(999);

        $result = $this->serviceWithoutRetryDelay($this->countingConsistencyService($calls))->upsert($context, $this->persistence);

        $this->assertSame(999, $result->id);
        $this->assertSame(1, $adjustments);
        $this->assertSame(1, $calls);
    }

    private function adjustmentLines(TransactionContext $context): int
    {
        return count(array_filter(
            $context->lineItems->all(),
            static fn (LineItem $item): bool => $item->uniqueId === 'rounding-adjustment',
        ));
    }

    /**
     * The real consistency service, with rounding adjustments enabled, counting how often
     * ensureConsistency() runs.
     */
    private function countingConsistencyService(int &$calls): LineItemConsistencyService
    {
        $this->settings->method('isLineItemConsistencyEnabled')->willReturn(true);
        $this->settings->method('getLineItemConsistencyMaxMinorUnits')->willReturn(Settings::DEFAULT_LINE_ITEM_CONSISTENCY_MAX_MINOR_UNITS);

        return new class ($this->settings, $this->logger, $calls) extends LineItemConsistencyService {
            public function __construct(Settings $settings, LoggerInterface $logger, private int &$calls)
            {
                parent::__construct($settings, $logger);
            }

            public function ensureConsistency(
                array $lineItems,
                float $expectedTotal,
                CurrencyCode $currencyCode,
                ?int $spaceId = null,
                ?int $transactionId = null,
            ): LineItemCollection {
                $this->calls++;

                return parent::ensureConsistency($lineItems, $expectedTotal, $currencyCode, $spaceId, $transactionId);
            }
        };
    }

    /** A context for updating transaction 123, with one product line. */
    private function updateContext(float $expectedGrandTotal, float $itemAmount): TransactionContext
    {
        $context = new TransactionContext();
        $context->spaceId = 1;
        $context->transactionId = 123;
        $context->merchantReference = 'ORDER-1';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->expectedGrandTotal = $expectedGrandTotal;
        $context->lineItems = new LineItemCollection($this->productLine($itemAmount));

        return $context;
    }

    public function testUpdateLineItemsAddsARoundingLineSoTheItemsMatchTheTotal(): void
    {
        $calls = 0;
        $transaction = $this->transactionInState(State::AUTHORIZED);
        $transaction->currency = new CurrencyCode('CHF');
        $this->gateway->method('get')->willReturn($transaction);
        $this->gateway->expects($this->once())
            ->method('updateLineItems')
            ->with(1, 123, $this->callback(static fn (LineItemCollection $items): bool => count($items) === 2
                && $items->all()[1]->uniqueId === 'rounding-adjustment'
                && $items->all()[1]->amountIncludingTax === -0.01))
            ->willReturn($this->lineItemVersion());

        $this->serviceWithoutRetryDelay($this->countingConsistencyService($calls))
            ->updateLineItems(1, 123, new LineItemCollection($this->productLine(30.00)), 29.99);
    }

    public function testUpdateLineItemsGivesRepeatedItemsTheirOwnUniqueId(): void
    {
        $transaction = $this->transactionInState(State::AUTHORIZED);
        $transaction->currency = new CurrencyCode('CHF');
        $this->gateway->method('get')->willReturn($transaction);
        $this->gateway->expects($this->once())
            ->method('updateLineItems')
            ->with(1, 123, $this->callback(static fn (LineItemCollection $items): bool => count(array_unique(array_column($items->all(), 'uniqueId'))) === 2))
            ->willReturn($this->lineItemVersion());

        $this->service->updateLineItems(1, 123, new LineItemCollection($this->productLine(30.00), $this->productLine(20.00)), 50.00);
    }

    public function testUpdateLineItemsRejectsATotalTheItemsDoNotMatch(): void
    {
        $calls = 0;
        $transaction = $this->transactionInState(State::AUTHORIZED);
        $transaction->currency = new CurrencyCode('CHF');
        $this->gateway->method('get')->willReturn($transaction);
        $this->gateway->expects($this->never())->method('updateLineItems');

        $this->expectException(TransactionException::class);

        $this->serviceWithoutRetryDelay($this->countingConsistencyService($calls))
            ->updateLineItems(1, 123, new LineItemCollection($this->productLine(30.00)), 50.00);
    }

    public function testUpdateLineItemsRejectsATransactionThatIsNotAuthorized(): void
    {
        $this->gateway->method('get')->willReturn($this->transactionInState(State::COMPLETED));
        $this->gateway->expects($this->never())->method('updateLineItems');

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('it is COMPLETED, not AUTHORIZED');

        $this->service->updateLineItems(1, 123, new LineItemCollection($this->productLine(30.00)), 30.00);
    }

    public function testUpdateLineItemsRejectsATransactionWithoutACurrency(): void
    {
        $this->gateway->method('get')->willReturn($this->transactionInState(State::AUTHORIZED));
        $this->gateway->expects($this->never())->method('updateLineItems');

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('reports no currency');

        $this->service->updateLineItems(1, 123, new LineItemCollection($this->productLine(30.00)), 30.00);
    }

    public function testUpdateLineItemsReturnsTheChange(): void
    {
        $version = $this->lineItemVersion();
        $transaction = $this->transactionInState(State::AUTHORIZED);
        $transaction->currency = new CurrencyCode('CHF');
        $this->gateway->method('get')->willReturn($transaction);
        $this->gateway->method('updateLineItems')->willReturn($version);

        $this->assertSame(
            $version,
            $this->service->updateLineItems(1, 123, new LineItemCollection($this->productLine(30.00)), 30.00),
        );
    }

    private function lineItemVersion(): TransactionLineItemVersion
    {
        return new TransactionLineItemVersion(9, 123, LineItemVersionState::SUCCESSFUL, 30.00);
    }

    private function productLine(float $amountIncludingTax): LineItem
    {
        $item = new LineItem();
        $item->uniqueId = 'product-1';
        $item->quantity = 1;
        $item->type = LineItem::TYPE_PRODUCT;
        $item->amountIncludingTax = $amountIncludingTax;
        $item->unitPriceIncludingTax = $amountIncludingTax;

        return $item;
    }
}
