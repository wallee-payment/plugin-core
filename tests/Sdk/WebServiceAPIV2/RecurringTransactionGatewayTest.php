<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV2;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RecurringTransactionGateway;
use Wallee\PluginCore\Transaction\State as StateEnum;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\Sdk\Model\Charge as SdkCharge;
use Wallee\Sdk\Model\ChargeState as SdkChargeState;
use Wallee\Sdk\Model\FailureReason as SdkFailureReason;
use Wallee\Sdk\Model\Transaction as SdkTransaction;
use Wallee\Sdk\Model\TransactionState as SdkTransactionState;
use Wallee\Sdk\Service\TransactionsService as SdkTransactionsService;

class RecurringTransactionGatewayTest extends TestCase
{
    private RecurringTransactionGateway $gateway;
    private MockObject|SdkProvider $sdkProvider;
    private MockObject|LoggerInterface $logger;
    private MockObject|SdkTransactionsService $transactionService;

    protected function setUp(): void
    {
        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->transactionService = $this->createMock(SdkTransactionsService::class);

        $this->sdkProvider->method('getService')
            ->with(SdkTransactionsService::class)
            ->willReturn($this->transactionService);

        $this->gateway = new RecurringTransactionGateway($this->sdkProvider, $this->logger);
    }

    public function testProcessRecurringPaymentReturnsTransaction(): void
    {
        $spaceId = 1;
        $transactionId = 200;

        // The charge returned by processWithToken
        $sdkCharge = new SdkCharge();
        $sdkCharge->setState(SdkChargeState::SUCCESSFUL);

        // The transaction fetched after the charge
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::FULFILL);

        // Step 1: processWithToken is called to charge via the token
        $this->transactionService->expects($this->once())
            ->method('postPaymentTransactionsIdProcessWithToken')
            ->with($transactionId, $spaceId)
            ->willReturn($sdkCharge);

        // Step 2: getPaymentTransactionsId is called to fetch the updated transaction
        $this->transactionService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId, ['billingAddress', 'lineItems', 'paymentConnectorConfiguration.paymentMethodConfiguration', 'shippingAddress', 'token'])
            ->willReturn($sdkTransaction);

        $result = $this->gateway->processRecurringPayment($spaceId, $transactionId);

        $this->assertInstanceOf(Transaction::class, $result);
        $this->assertEquals($transactionId, $result->id);
        $this->assertEquals($spaceId, $result->spaceId);
        $this->assertEquals(StateEnum::FULFILL, $result->state);
    }

    public function testProcessRecurringPaymentThrowsExceptionOnError(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("API Error");

        // When processWithToken fails, the exception propagates
        $this->transactionService->expects($this->once())
            ->method('postPaymentTransactionsIdProcessWithToken')
            ->willThrowException(new \Exception("API Error"));

        $this->gateway->processRecurringPayment(1, 200);
    }

    public function testProcessRecurringPaymentRetainsLocalizedFailureReason(): void
    {
        $spaceId = 1;
        $transactionId = 200;

        // The charge itself completes; the fetched transaction reports the failure.
        $sdkCharge = new SdkCharge();
        $sdkCharge->setState(SdkChargeState::SUCCESSFUL);

        $failureReason = new SdkFailureReason();
        $failureReason->setDescription([
            'en-US' => 'Card expired',
            'de-DE' => 'Karte abgelaufen',
        ]);

        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId($transactionId);
        $sdkTransaction->setLinkedSpaceId($spaceId);
        $sdkTransaction->setVersion(1);
        $sdkTransaction->setState(SdkTransactionState::FAILED);
        $sdkTransaction->setFailureReason($failureReason);
        $sdkTransaction->setUserFailureMessage('Your card has expired.');

        $this->transactionService->expects($this->once())
            ->method('postPaymentTransactionsIdProcessWithToken')
            ->with($transactionId, $spaceId)
            ->willReturn($sdkCharge);

        $this->transactionService->expects($this->once())
            ->method('getPaymentTransactionsId')
            ->with($transactionId, $spaceId, ['billingAddress', 'lineItems', 'paymentConnectorConfiguration.paymentMethodConfiguration', 'shippingAddress', 'token'])
            ->willReturn($sdkTransaction);

        $result = $this->gateway->processRecurringPayment($spaceId, $transactionId);

        $this->assertEquals(StateEnum::FAILED, $result->state);
        $this->assertNotNull($result->failureReason);
        $this->assertSame('Card expired', $result->failureReason->localize('en-US'));
        $this->assertSame('Karte abgelaufen', $result->failureReason->localize('de-DE'));
        $this->assertNotNull($result->userFailureMessage);
        $this->assertSame('Your card has expired.', $result->userFailureMessage->localize('en-US'));
    }
}
