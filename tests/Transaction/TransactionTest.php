<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Transaction;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\State;

class TransactionTest extends TestCase
{
    public function testRequireCurrencyRejectsAMissingCurrency(): void
    {
        $transaction = new Transaction();
        $transaction->id = 1001;

        $this->expectException(TransactionException::class);
        $this->expectExceptionMessage('Transaction 1001 reports no currency.');

        $transaction->requireCurrency();
    }

    public function testRequireCurrencyReturnsTheCurrency(): void
    {
        $transaction = new Transaction();
        $transaction->currency = new CurrencyCode('CHF');

        $this->assertSame($transaction->currency, $transaction->requireCurrency());
    }

    public function testToString(): void
    {
        $transaction = new Transaction();
        $transaction->id = 1001;
        $transaction->spaceId = 1;
        $transaction->merchantReference = 'ORDER-123';
        $transaction->state = State::AUTHORIZED;

        $json = (string) $transaction;
        $this->assertJson($json);
        $decoded = json_decode($json, true);

        $this->assertEquals(1001, $decoded['id']);
        $this->assertEquals(1, $decoded['spaceId']);
        $this->assertEquals('ORDER-123', $decoded['merchantReference']);

        $this->assertArrayHasKey('state', $decoded);
    }
}
