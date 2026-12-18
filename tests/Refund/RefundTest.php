<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Refund;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Refund\Exception\RefundException;
use Wallee\PluginCore\Refund\Refund;
use Wallee\PluginCore\Refund\State;

class RefundTest extends TestCase
{
    /**
     * @param list<float>|null $amountsLeft The amounts of the line items left, or null when not reported.
     */
    private static function refundLeaving(?array $amountsLeft, State $state = State::SUCCESSFUL, ?string $currency = 'CHF'): Refund
    {
        $refund = new Refund();
        $refund->state = $state;
        $refund->currency = $currency !== null ? new CurrencyCode($currency) : null;
        if ($amountsLeft !== null) {
            $refund->reducedLineItems = new LineItemCollection(...array_map(static function (float $amount): LineItem {
                $item = new LineItem();
                $item->amountIncludingTax = $amount;

                return $item;
            }, $amountsLeft));
        }

        return $refund;
    }

    /**
     * @return iterable<string, array{Refund, bool}>
     */
    public static function refunds(): iterable
    {
        yield 'every line left at zero' => [self::refundLeaving([0.0, 0.0]), true];
        yield 'no line left' => [self::refundLeaving([]), true];
        yield 'a line left' => [self::refundLeaving([0.0, 10.0]), false];
        yield 'one cent left' => [self::refundLeaving([0.01]), false];
        yield 'only float noise left' => [self::refundLeaving([0.1, 0.2, -0.3]), true];
        yield 'a product and its discount left' => [self::refundLeaving([18.0, -3.0]), false];
        yield 'a third decimal left in a currency that has it' => [self::refundLeaving([0.001], currency: 'KWD'), false];
        yield 'line items left not reported' => [self::refundLeaving(null), false];
        yield 'pending' => [self::refundLeaving([0.0], State::PENDING), false];
        yield 'failed' => [self::refundLeaving([0.0], State::FAILED), false];
    }

    #[DataProvider('refunds')]
    public function testIsFullyRefundedOnlyWhenASuccessfulRefundLeavesNothing(Refund $refund, bool $expected): void
    {
        $this->assertSame($expected, $refund->isFullyRefunded());
    }

    public function testIsFullyRefundedRejectsARefundWithoutACurrency(): void
    {
        $refund = self::refundLeaving([0.0], currency: null);
        $refund->id = 500;

        $this->expectException(RefundException::class);
        $this->expectExceptionMessage('Refund 500 reports no currency.');

        $refund->isFullyRefunded();
    }

    public function testToString(): void
    {
        $refund = new Refund();
        $refund->id = 500;
        $refund->amount = 10.50;
        $refund->state = State::SUCCESSFUL;
        $refund->transactionId = 1001;
        $refund->externalId = 'REF-001';

        $json = (string) $refund;
        $this->assertJson($json);
        $decoded = json_decode($json, true);

        $this->assertEquals(500, $decoded['id']);
        $this->assertEquals(10.50, $decoded['amount']);
        $this->assertEquals(1001, $decoded['transactionId']);
        $this->assertEquals('REF-001', $decoded['externalId']);
        $this->assertArrayHasKey('state', $decoded);
    }
}
