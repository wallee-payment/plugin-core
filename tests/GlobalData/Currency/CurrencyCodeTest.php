<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\GlobalData\Currency;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;

class CurrencyCodeTest extends TestCase
{
    /**
     * @return array<string, array{float, float, string, bool}>
     */
    public static function areAmountsEqualProvider(): array
    {
        return [
            'identical EUR amounts are equal' => [20.00, 20.00, 'EUR', true],
            'EUR amounts differing beyond 2 decimals are equal once rounded' => [20.001, 20.004, 'EUR', true],
            'EUR amounts differing by a full cent are not equal' => [20.00, 20.01, 'EUR', false],
            'floating-point noise below the currency precision is ignored' => [19.999999999998, 20.0, 'EUR', true],
            'JPY amounts differing by less than a whole unit are equal' => [1500.4, 1500.0, 'JPY', true],
            'JPY amounts differing by a whole unit are not equal' => [1500.0, 1501.0, 'JPY', false],
            'KWD amounts differing beyond 3 decimals are equal once rounded' => [10.1231, 10.1234, 'KWD', true],
            'KWD amounts differing by a full fils are not equal' => [10.123, 10.124, 'KWD', false],
        ];
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function decimalsProvider(): array
    {
        return [
            'JPY has 0 decimals' => ['JPY', 0],
            'KRW has 0 decimals' => ['KRW', 0],
            'lowercase jpy is treated the same as JPY' => ['jpy', 0],
            'KWD has 3 decimals' => ['KWD', 3],
            'BHD has 3 decimals' => ['BHD', 3],
            'EUR has 2 decimals' => ['EUR', 2],
            'CHF has 2 decimals' => ['CHF', 2],
            'an unlisted code has 2 decimals' => ['XYZ', 2],
        ];
    }

    /**
     * @return array<string, array{float, string, string}>
     */
    public static function formatProvider(): array
    {
        return [
            'EUR keeps 2 decimals' => [50.0, 'EUR', '50.00'],
            'EUR rounds to 2 decimals' => [10.005, 'EUR', '10.01'],
            'JPY has no decimals' => [1500.0, 'JPY', '1500'],
            'KWD keeps 3 decimals' => [10.005, 'KWD', '10.005'],
            'no thousands grouping' => [1234567.891, 'EUR', '1234567.89'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCodeProvider(): array
    {
        return [
            'empty' => [''],
            'too short' => ['EU'],
            'too long' => ['EURO'],
            'a symbol' => ['€'],
            'a numeric code' => ['978'],
            'a space around it' => ['EUR '],
            'a line break after it' => ["EUR\n"],
        ];
    }

    /**
     * @return array<string, array{float, string, float}>
     */
    public static function roundProvider(): array
    {
        return [
            'JPY rounds to whole units' => [1500.75, 'JPY', 1501.0],
            'KRW rounds to whole units' => [999.5, 'KRW', 1000.0],
            'KWD rounds to 3 decimals' => [10.12345, 'KWD', 10.123],
            'BHD rounds to 3 decimals' => [10.1256, 'BHD', 10.126],
            'EUR rounds to 2 decimals' => [10.126, 'EUR', 10.13],
            'CHF rounds to 2 decimals' => [10.994, 'CHF', 10.99],
        ];
    }

    #[DataProvider('areAmountsEqualProvider')]
    public function testAreAmountsEqual(float $amount1, float $amount2, string $code, bool $expected): void
    {
        $this->assertSame($expected, (new CurrencyCode($code))->areAmountsEqual($amount1, $amount2));
    }

    public function testCodesAreStoredInCapitals(): void
    {
        $this->assertSame('CHF', (new CurrencyCode('chf'))->value);
    }

    #[DataProvider('decimalsProvider')]
    public function testDecimals(string $code, int $expected): void
    {
        $this->assertSame($expected, (new CurrencyCode($code))->decimals());
    }

    public function testEqualsComparesTheCode(): void
    {
        $this->assertTrue((new CurrencyCode('CHF'))->equals(new CurrencyCode('chf')));
        $this->assertFalse((new CurrencyCode('CHF'))->equals(new CurrencyCode('EUR')));
    }

    #[DataProvider('formatProvider')]
    public function testFormat(float $amount, string $code, string $expected): void
    {
        $this->assertSame($expected, (new CurrencyCode($code))->format($amount));
    }

    #[DataProvider('invalidCodeProvider')]
    public function testInvalidCodesAreRejected(string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CurrencyCode($code);
    }

    #[DataProvider('roundProvider')]
    public function testRound(float $amount, string $code, float $expected): void
    {
        $this->assertSame($expected, (new CurrencyCode($code))->round($amount));
    }

    public function testTextAndJsonAreTheCode(): void
    {
        $this->assertSame('CHF', (string) new CurrencyCode('CHF'));
        $this->assertSame('"CHF"', json_encode(new CurrencyCode('CHF')));
    }
}
