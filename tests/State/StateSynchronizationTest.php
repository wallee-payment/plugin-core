<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\State;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\DeliveryIndication\State as PluginCoreDeliveryIndicationState;
use Wallee\PluginCore\ManualTask\State as PluginCoreManualTaskState;
use Wallee\PluginCore\PaymentMethod\State as PluginCorePaymentMethodState;
use Wallee\PluginCore\Refund\State as PluginCoreRefundState;
use Wallee\PluginCore\Token\Version\State as PluginCoreTokenVersionState;
use Wallee\PluginCore\Transaction\Completion\State as PluginCoreTransactionCompletionState;
use Wallee\PluginCore\Transaction\Invoice\State as PluginCoreTransactionInvoiceState;
use Wallee\PluginCore\Transaction\LineItemVersion\State as PluginCoreTransactionLineItemVersionState;
use Wallee\PluginCore\Transaction\State as PluginCoreTransactionState;
use Wallee\PluginCore\Transaction\Void\State as PluginCoreTransactionVoidState;
use Wallee\Sdk\Model\CreationEntityState as SdkCreationEntityState;
use Wallee\Sdk\Model\DeliveryIndicationState as SdkDeliveryIndicationState;
use Wallee\Sdk\Model\ManualTaskState as SdkManualTaskState;
use Wallee\Sdk\Model\RefundState as SdkRefundState;
use Wallee\Sdk\Model\TokenVersionState as SdkTokenVersionState;
use Wallee\Sdk\Model\TransactionCompletionState as SdkTransactionCompletionState;
use Wallee\Sdk\Model\TransactionInvoiceState as SdkTransactionInvoiceState;
use Wallee\Sdk\Model\TransactionLineItemVersionState as SdkTransactionLineItemVersionState;
use Wallee\Sdk\Model\TransactionState as SdkTransactionState;
use Wallee\Sdk\Model\TransactionVoidState as SdkTransactionVoidState;

/**
 * Contract test that guarantees PluginCore's internal enums stay in sync with the SDK.
 *
 * If the SDK introduces a new state that our enums don't cover, this test will
 * fail immediately — preventing silent mapping bugs at runtime.
 */
class StateSynchronizationTest extends TestCase
{
    /**
     * @return array<string, array{0: class-string, 1: class-string}>
     */
    public static function stateMappingProvider(): array
    {
        return [
            'Delivery Indication States' => [
                SdkDeliveryIndicationState::class,
                PluginCoreDeliveryIndicationState::class,
            ],
            'Manual Task States' => [
                SdkManualTaskState::class,
                PluginCoreManualTaskState::class,
            ],
            'Payment Method States' => [
                SdkCreationEntityState::class,
                PluginCorePaymentMethodState::class,
            ],
            'Refund States' => [
                SdkRefundState::class,
                PluginCoreRefundState::class,
            ],
            'Token Version States' => [
                SdkTokenVersionState::class,
                PluginCoreTokenVersionState::class,
            ],
            'Transaction States' => [
                SdkTransactionState::class,
                PluginCoreTransactionState::class,
            ],
            'Transaction Completion States' => [
                SdkTransactionCompletionState::class,
                PluginCoreTransactionCompletionState::class,
            ],
            'Transaction Invoice States' => [
                SdkTransactionInvoiceState::class,
                PluginCoreTransactionInvoiceState::class,
            ],
            'Transaction Line Item Version States' => [
                SdkTransactionLineItemVersionState::class,
                PluginCoreTransactionLineItemVersionState::class,
            ],
            'Transaction Void States' => [
                SdkTransactionVoidState::class,
                PluginCoreTransactionVoidState::class,
            ],
        ];
    }

    #[DataProvider('stateMappingProvider')]
    public function testInternalEnumCoversAllSdkStates(string $sdkStateClass, string $internalEnumClass): void
    {
        $sdkStates = $sdkStateClass::getAllowableEnumValues();
        $internalEnumValues = array_map(fn ($case) => $case->value, $internalEnumClass::cases());

        foreach ($sdkStates as $sdkState) {
            $this->assertContains(
                $sdkState,
                $internalEnumValues,
                "SDK state '{$sdkState}' is missing from internal enum {$internalEnumClass}",
            );
        }
    }
}
