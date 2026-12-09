<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Webhook;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Webhook\State;
use Wallee\PluginCore\Webhook\WebhookUrl;

class WebhookUrlTest extends TestCase
{
    public function testToString(): void
    {
        $url = new WebhookUrl(1, 'Test Webhook', 'https://example.com/webhook', State::ACTIVE);

        $json = (string) $url;
        $this->assertJson($json);
        $this->assertJsonStringEqualsJsonString('{"id":1,"name":"Test Webhook","url":"https://example.com/webhook","state":"ACTIVE"}', $json);
    }
}
