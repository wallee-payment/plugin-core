<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Render\ExpressCheckoutRenderOptions;

/**
 * The options object is the only place shop-supplied strings enter the rendered widget, so its
 * constructor is where they are vetted.
 */
class ExpressCheckoutRenderOptionsTest extends TestCase
{
    public function testDefaultsLeaveLayoutToTheHandlerScript(): void
    {
        $options = new ExpressCheckoutRenderOptions();

        $this->assertSame('express-checkout-container', $options->containerId);
        $this->assertNull($options->maxColumns);
        $this->assertNull($options->maxRows);
        $this->assertNull($options->nonce);
    }

    public function testAcceptsTheHandlerLayoutBounds(): void
    {
        $narrow = new ExpressCheckoutRenderOptions(maxColumns: 1, maxRows: 1);
        $wide = new ExpressCheckoutRenderOptions(
            containerId: 'wallet_buttons-2',
            maxColumns: ExpressCheckoutRenderOptions::MAX_COLUMNS,
            maxRows: ExpressCheckoutRenderOptions::MAX_ROWS,
            nonce: 'abc123',
        );

        $this->assertSame(1, $narrow->maxColumns);
        $this->assertSame(1, $narrow->maxRows);
        $this->assertSame('wallet_buttons-2', $wide->containerId);
        $this->assertSame(6, $wide->maxColumns);
        $this->assertSame(10, $wide->maxRows);
        $this->assertSame('abc123', $wide->nonce);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeContainerIdProvider(): array
    {
        return [
            'blank' => [''],
            'whitespace' => ['express checkout'],
            'html attribute breakout' => ['x" onload="alert(1)'],
            'javascript string breakout' => ["x'); alert(1); ('"],
            'script tag' => ['</script><script>alert(1)</script>'],
            'css selector characters' => ['#container.wallet'],
            // The handler looks the container up with querySelector('#' + id), which throws for
            // an ID starting with a digit.
            'leading digit' => ['2-wallet-buttons'],
            'leading hyphen' => ['-wallet-buttons'],
        ];
    }

    #[DataProvider('unsafeContainerIdProvider')]
    public function testRejectsContainerIdsThatAreNotSafeInBothHtmlAndJavascript(string $containerId): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ExpressCheckoutRenderOptions(containerId: $containerId);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function outOfRangeColumnsProvider(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'seven' => [7]];
    }

    #[DataProvider('outOfRangeColumnsProvider')]
    public function testRejectsColumnsOutsideTheHandlerRange(int $maxColumns): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ExpressCheckoutRenderOptions(maxColumns: $maxColumns);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function outOfRangeRowsProvider(): array
    {
        return ['zero' => [0], 'negative' => [-3], 'eleven' => [11]];
    }

    #[DataProvider('outOfRangeRowsProvider')]
    public function testRejectsRowsOutsideTheHandlerRange(int $maxRows): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ExpressCheckoutRenderOptions(maxRows: $maxRows);
    }
}
