<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Render;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Render\ExpressCheckoutWidgetData;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * The widget data is the headless frontend's whole picture of the session. Its field list is the
 * privacy boundary, so the test pins the serialized shape rather than individual getters.
 */
class ExpressCheckoutWidgetDataTest extends TestCase
{
    public function testSerializesToExactlyTheFieldsTheBrowserNeeds(): void
    {
        $data = new ExpressCheckoutWidgetData(
            new Url('https://app-wallee.com/assets/payment/express-checkout-handler.js'),
            new Url('https://shop.example.com/express-checkout/session'),
            'express-checkout-container',
            maxColumns: 3,
            maxRows: 2,
        );

        $decoded = json_decode((string) $data, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(
            ['scriptUrl', 'sessionEndpointUrl', 'containerId', 'maxColumns', 'maxRows'],
            array_keys($decoded),
        );
        $this->assertSame('https://app-wallee.com/assets/payment/express-checkout-handler.js', $decoded['scriptUrl']);
        $this->assertSame('https://shop.example.com/express-checkout/session', $decoded['sessionEndpointUrl']);
        $this->assertSame('express-checkout-container', $decoded['containerId']);
        $this->assertSame(3, $decoded['maxColumns']);
        $this->assertSame(2, $decoded['maxRows']);
    }

    public function testLayoutBoundsDefaultToNullSoTheHandlerDecides(): void
    {
        $data = new ExpressCheckoutWidgetData(
            new Url('https://app-wallee.com/assets/payment/express-checkout-handler.js'),
            new Url('https://shop.example.com/express-checkout/session'),
            'express-checkout-container',
        );

        $this->assertNull($data->maxColumns);
        $this->assertNull($data->maxRows);
    }

    /**
     * The page carries no session value at all: the token arrives later, from the session
     * endpoint.
     */
    public function testHasNoFieldForAnySessionValue(): void
    {
        $properties = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            (new \ReflectionClass(ExpressCheckoutWidgetData::class))->getProperties(),
        );

        foreach (['sessionUuid', 'sessionId', 'sessionToken', 'lineItems', 'shippingAddress', 'billingAddress'] as $forbidden) {
            $this->assertNotContains($forbidden, $properties);
        }
    }
}
