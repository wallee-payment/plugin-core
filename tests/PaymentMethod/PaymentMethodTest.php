<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\PaymentMethod;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\PaymentMethod\PaymentMethod;
use Wallee\PluginCore\PaymentMethod\State;

class PaymentMethodTest extends TestCase
{
    /**
     * Factory helper to construct a PaymentMethod with only the imageUrl varying.
     */
    private function createMethodWithImageUrl(?string $imageUrl): PaymentMethod
    {
        return new PaymentMethod(
            id: 1,
            spaceId: 1,
            state: State::ACTIVE,
            title: new LocalizedString([]),
            description: new LocalizedString(null),
            sortOrder: 0,
            imageUrl: $imageUrl,
        );
    }

    /**
     * Verifies that the relative path is correctly extracted after the 'resource/' segment.
     */
    public function testExtractsRelativePathCorrectly(): void
    {
        $method = $this->createMethodWithImageUrl('https://app-wallee.com/s/123/resource/payment/icon.svg');

        $this->assertSame('payment/icon.svg', $method->getRelativeImagePath());
    }

    /**
     * Verifies that the signature is consistent and changes when properties change.
     */
    public function testGetSignature(): void
    {
        $method = new PaymentMethod(
            85,
            1,
            State::ACTIVE,
            new LocalizedString(['en-US' => 'Credit Card']),
            new LocalizedString(['en-US' => 'Pay with CC']),
            10,
            'https://example.com/cc.png',
        );

        $signature1 = $method->getSignature();
        $this->assertIsString($signature1);
        $this->assertEquals($signature1, $method->getSignature(), 'Signature must be consistent');

        // Change title
        $method2 = new PaymentMethod(
            85,
            1,
            State::ACTIVE,
            new LocalizedString(['en-US' => 'New Title']),
            new LocalizedString(['en-US' => 'Pay with CC']),
            10,
            'https://example.com/cc.png',
        );
        $this->assertNotEquals($signature1, $method2->getSignature(), 'Signature must change when title changes');

        // Change state
        $method3 = new PaymentMethod(
            85,
            1,
            State::INACTIVE,
            new LocalizedString(['en-US' => 'Credit Card']),
            new LocalizedString(['en-US' => 'Pay with CC']),
            10,
            'https://example.com/cc.png',
        );
        $this->assertNotEquals($signature1, $method3->getSignature(), 'Signature must change when state changes');
    }

    /**
     * A null imageUrl must produce an empty string without triggering PHP 8.2 deprecation warnings.
     */
    public function testHandlesNullUrl(): void
    {
        $method = $this->createMethodWithImageUrl(null);

        $this->assertSame('', $method->getRelativeImagePath());
    }

    /**
     * When the URL does not contain a 'resource/' segment, the full URL is returned as-is.
     */
    public function testReturnsOriginalStringIfResourceNotFound(): void
    {
        $method = $this->createMethodWithImageUrl('https://app-wallee.com/images/icon.svg');

        $this->assertSame('https://app-wallee.com/images/icon.svg', $method->getRelativeImagePath());
    }

    /**
     * The payment method never changes for a configuration, so it stays out of the
     * signature: signatures stored before it existed must still match.
     */
    public function testSignatureIgnoresThePaymentMethodId(): void
    {
        $title = new LocalizedString(['en-US' => 'Credit Card']);
        $description = new LocalizedString(['en-US' => 'Pay with CC']);
        $without = new PaymentMethod(85, 1, State::ACTIVE, $title, $description, 10, 'https://example.com/cc.png');
        $with = new PaymentMethod(85, 1, State::ACTIVE, $title, $description, 10, 'https://example.com/cc.png', 1460);

        $this->assertSame(1460, $with->paymentMethodId);
        $this->assertNull($without->paymentMethodId);
        $this->assertSame($without->getSignature(), $with->getSignature());
        $this->assertSame(
            \md5(\serialize([State::ACTIVE, $title->jsonSerialize(), $description->jsonSerialize(), 10, 'https://example.com/cc.png'])),
            $with->getSignature(),
        );
    }

    /**
     * Verifies that query parameters (e.g. for cache busting) are stripped from the path.
     */
    public function testStripsQueryParameters(): void
    {
        $method = $this->createMethodWithImageUrl('https://app-wallee.com/s/123/resource/payment/twint.svg?strategy=snapshot');

        $this->assertSame('payment/twint.svg', $method->getRelativeImagePath());
    }

    /**
     * Verifies JSON serialization.
     */
    public function testToString(): void
    {
        $method = new PaymentMethod(
            85,
            1,
            State::ACTIVE,
            new LocalizedString(['en-US' => 'Credit Card']),
            new LocalizedString(['en-US' => 'Pay securely with CC']),
            10,
            'https://example.com/cc.png',
        );

        $json = (string) $method;
        $this->assertJson($json);
        $decoded = json_decode($json, true);

        $this->assertEquals(85, $decoded['id']);
        $this->assertEquals(1, $decoded['spaceId']);
        $this->assertEquals('ACTIVE', $decoded['state']);
        $this->assertEquals(10, $decoded['sortOrder']);
        $this->assertEquals('https://example.com/cc.png', $decoded['imageUrl']);

        // The VO serializes to its raw data, so the title should be the array
        $this->assertIsArray($decoded['title']);
        $this->assertEquals('Credit Card', $decoded['title']['en-US']);
    }
}
