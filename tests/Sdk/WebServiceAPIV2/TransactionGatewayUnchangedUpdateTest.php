<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\CacheInterface;
use Wallee\PluginCore\Tax\Tax;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\Sdk\Model\Transaction as SdkTransaction;
use Wallee\Sdk\Model\TransactionPending as SdkTransactionPending;
use Wallee\Sdk\Model\TransactionState as SdkTransactionState;
use Wallee\Sdk\Service\TransactionsService as SdkTransactionsService;

/**
 * With a cache configured, an update carrying exactly the data last sent is skipped.
 *
 * The SDK service is a stand-in for the API: every update it receives raises the
 * transaction's version, as the API does even when the data is the same.
 */
class TransactionGatewayUnchangedUpdateTest extends TestCase
{
    private InMemoryCache $cache;
    private bool $loseResponse = false;

    /** Runs while an update is being sent, as a parallel request would. */
    private ?\Closure $meanwhile = null;

    /** @var list<SdkTransactionPending> */
    private array $updates = [];

    private int $version = 0;

    /**
     * @return iterable<string, array{\Closure(TransactionContext): void}>
     */
    public static function changes(): iterable
    {
        yield 'amount' => [static function (TransactionContext $c): void {
            $c->lineItems->all()[0]->amountIncludingTax = 12.00;
        }];
        yield 'tax' => [static function (TransactionContext $c): void {
            $c->lineItems->all()[0]->addTax(new Tax('Extra', 1.0));
        }];
        yield 'address' => [static function (TransactionContext $c): void {
            $c->billingAddress->city = 'Zurich';
        }];
        yield 'customer ID' => [static function (TransactionContext $c): void {
            $c->customerId = '42';
        }];
        yield 'metadata' => [static function (TransactionContext $c): void {
            $c->metaData = ['source' => 'web'];
        }];
    }

    private static function context(float $amount = 10.00): TransactionContext
    {
        $item = new LineItem();
        $item->uniqueId = 'product';
        $item->sku = 'product';
        $item->name = 'Product';
        $item->quantity = 1;
        $item->amountIncludingTax = $amount;
        $item->addTax(new Tax('VAT', 8.1));

        $context = new TransactionContext();
        $context->spaceId = 123;
        $context->merchantReference = 'ORDER-1';
        $context->currencyCode = new CurrencyCode('CHF');
        $context->language = 'en-US';
        $context->billingAddress = new Address();
        $context->billingAddress->country = 'CH';
        $context->lineItems = new LineItemCollection($item);

        return $context;
    }

    /**
     * Each call is a new gateway, as in a new request.
     */
    private function gateway(?CacheInterface $cache): TransactionGateway
    {
        $api = $this->createMock(SdkTransactionsService::class);
        $api->method('postPaymentTransactions')->willReturnCallback(fn (): SdkTransaction => $this->nextVersion());
        $api->method('patchPaymentTransactionsId')->willReturnCallback(function (int $id, int $spaceId, SdkTransactionPending $pending): SdkTransaction {
            $this->updates[] = $pending;
            $updated = $this->nextVersion();
            $meanwhile = $this->meanwhile;
            $this->meanwhile = null;
            if ($meanwhile !== null) {
                $meanwhile();
            }
            if ($this->loseResponse) {
                throw new \RuntimeException('The connection was lost.');
            }

            return $updated;
        });

        $sdkProvider = $this->createMock(SdkProvider::class);
        $sdkProvider->method('getService')->willReturn($api);
        $sdkProvider->method('getCache')->willReturn($cache);

        return new TransactionGateway($sdkProvider, $this->createMock(LoggerInterface::class), $this->createMock(Settings::class));
    }

    private function nextVersion(): SdkTransaction
    {
        $transaction = new SdkTransaction();
        $transaction->setId(456);
        $transaction->setLinkedSpaceId(123);
        $transaction->setVersion(++$this->version);
        $transaction->setState(SdkTransactionState::PENDING);

        return $transaction;
    }

    private function read(): Transaction
    {
        $transaction = new Transaction();
        $transaction->id = 456;
        $transaction->version = $this->version;

        return $transaction;
    }

    protected function setUp(): void
    {
        $this->cache = new InMemoryCache();
    }

    /**
     * @param \Closure(TransactionContext): void $change
     */
    #[DataProvider('changes')]
    public function testAChangedUpdateIsSent(\Closure $change): void
    {
        $this->gateway($this->cache)->update($this->read(), self::context());
        $changed = self::context();
        $change($changed);

        $this->gateway($this->cache)->update($this->read(), $changed);

        $this->assertCount(2, $this->updates);
    }

    public function testAFirstUpdateEqualToTheCreateIsSkipped(): void
    {
        $this->gateway($this->cache)->create(self::context());

        $this->gateway($this->cache)->update($this->read(), self::context());

        $this->assertCount(0, $this->updates);
    }

    public function testAnUnchangedUpdateIsSkippedAndReturnsTheReadTransaction(): void
    {
        $this->gateway($this->cache)->update($this->read(), self::context());
        $read = $this->read();

        $result = $this->gateway($this->cache)->update($read, self::context());

        $this->assertCount(1, $this->updates);
        $this->assertSame($read, $result);
    }

    /**
     * The lost update changed 10.00 to 12.00; going back to 10.00 must reach the API.
     */
    public function testAnUpdateAfterALostResponseIsSent(): void
    {
        $this->gateway($this->cache)->update($this->read(), self::context(10.00));
        $this->loseResponse = true;
        try {
            $this->gateway($this->cache)->update($this->read(), self::context(12.00));
            $this->fail('The lost response should be reported.');
        } catch (TransactionException) {
            $this->loseResponse = false;
        }

        $this->gateway($this->cache)->update($this->read(), self::context(10.00));

        $this->assertCount(3, $this->updates);
    }

    /**
     * A slow request (10.00) finishes after a parallel one that updated later (12.00): the
     * transaction holds 12.00, so sending 10.00 is a change and 12.00 is not.
     */
    public function testASlowerRequestDoesNotReplaceTheFingerprintOfALaterUpdate(): void
    {
        $this->meanwhile = fn () => $this->gateway($this->cache)->update($this->read(), self::context(12.00));
        $this->gateway($this->cache)->update($this->read(), self::context(10.00));
        $this->assertCount(2, $this->updates);

        $this->gateway($this->cache)->update($this->read(), self::context(12.00));
        $this->assertCount(2, $this->updates, 'The later update is the one remembered.');

        $this->gateway($this->cache)->update($this->read(), self::context(10.00));
        $this->assertCount(3, $this->updates);
    }

    public function testChangingTheDataBackIsSent(): void
    {
        foreach ([10.00, 12.00, 10.00] as $amount) {
            $this->gateway($this->cache)->update($this->read(), self::context($amount));
        }

        $this->assertCount(3, $this->updates);
    }

    public function testEveryUpdateIsSentWhenTheCacheFails(): void
    {
        $broken = $this->createMock(CacheInterface::class);
        foreach (['get', 'set', 'delete'] as $method) {
            $broken->method($method)->willThrowException(new \RuntimeException('Connection refused'));
        }

        $this->gateway($broken)->update($this->read(), self::context());
        $this->gateway($broken)->update($this->read(), self::context());

        $this->assertCount(2, $this->updates);
    }

    public function testEveryUpdateIsSentWithoutACache(): void
    {
        $this->gateway(null)->update($this->read(), self::context());
        $this->gateway(null)->update($this->read(), self::context());

        $this->assertCount(2, $this->updates);
    }

    public function testShowingThePaymentFormDoesNotCountAsAChange(): void
    {
        $this->gateway($this->cache)->update($this->read(), self::context());
        $this->nextVersion();

        $this->gateway($this->cache)->update($this->read(), self::context());

        $this->assertCount(1, $this->updates);
    }

    public function testTheCacheHoldsNoCustomerData(): void
    {
        $context = self::context();
        $context->billingAddress->street = 'Bahnhofstrasse 1';

        $this->gateway($this->cache)->update($this->read(), $context);

        $this->assertStringNotContainsString('Bahnhofstrasse', serialize($this->cache->all()));
    }

    public function testThePlacedOrderIsAlwaysSent(): void
    {
        $this->gateway($this->cache)->update($this->read(), self::context());
        $placed = self::context();
        $placed->orderPlaced = true;

        $this->gateway($this->cache)->update($this->read(), $placed);

        $this->assertCount(2, $this->updates);
    }
}
