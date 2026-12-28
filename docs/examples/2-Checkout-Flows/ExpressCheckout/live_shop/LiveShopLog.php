<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Examples\ExpressCheckout\LiveShop;

use Wallee\PluginCore\Examples\Common\SimpleLogger;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * The live shop's narration: one line per thing that happened, tagged with who did it.
 *
 * Not something a shop plugin needs. It exists so the page can show, next to the widget, what the
 * shop, PluginCore, the browser and the Wallee Portal are doing at each step. Lines
 * are appended to a JSON-lines file, which the page polls, and echoed to the terminal running the
 * server.
 *
 * Sources:
 *
 *   - browser ..... what the page's own script reported (widget shown, wallet cancelled)
 *   - shop ........ what this shop's routes and adapters decided
 *   - PluginCore .. PluginCore's own log, unchanged
 *   - Portal ...... a request the Wallee Portal sent to the shop
 */
final class LiveShopLog
{
    public const SOURCE_BROWSER = 'browser';
    public const SOURCE_SHOP = 'shop';
    public const SOURCE_PLUGINCORE = 'PluginCore';
    public const SOURCE_PORTAL = 'Portal';

    public function __construct(private readonly string $file)
    {
    }

    /**
     * @param array<string, mixed> $context Shown after the message. Never put a session token,
     *        a session UUID or a credential in here: the log is shown in the browser.
     */
    public function write(string $source, string $message, array $context = [], string $level = 'info'): void
    {
        // A session UUID is the credential guarding the shop's inbound routes. Whatever logs one,
        // the page shows only its first block.
        $message = self::maskUuids($message);
        $context = json_decode(self::maskUuids((string) json_encode($context)), true) ?: [];

        $line = [
            'time' => date('H:i:s'),
            'source' => $source,
            'level' => strtolower($level),
            'message' => $message,
            'context' => $context === [] ? null : $context,
        ];

        file_put_contents($this->file, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);

        $suffix = $context === [] ? '' : ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents('php://stderr', sprintf("%s %-10s %s%s\n", $line['time'], $source, $message, $suffix));
    }

    private static function maskUuids(string $text): string
    {
        return (string) preg_replace('/\b([0-9a-f]{8})-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '$1-…', $text);
    }

    /**
     * The lines from position $from on, and the position to ask for next.
     *
     * @return array{next: int, lines: list<array<string, mixed>>}
     */
    public function readFrom(int $from): array
    {
        if (!is_file($this->file)) {
            return ['next' => 0, 'lines' => []];
        }

        $all = file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $lines = [];

        foreach (array_slice($all, max(0, $from)) as $raw) {
            $decoded = json_decode($raw, true);

            if (is_array($decoded)) {
                $lines[] = $decoded;
            }
        }

        return ['next' => count($all), 'lines' => $lines];
    }
}

/**
 * Routes PluginCore's log into the live shop's narration, debug level included, so that every
 * call PluginCore makes to the Wallee Portal shows up on the page.
 */
final class PluginCoreLogBridge extends SimpleLogger
{
    public function __construct(private readonly LiveShopLog $log)
    {
        parent::__construct(debug: true);
    }

    public function log(mixed $level, \Stringable|string $message, array $context = []): void
    {
        // PluginCore tags its lines with the domain it logs for; the page already says who spoke.
        unset($context['domain'], $context['source'], $context['subdomain']);
        $message = (string) preg_replace('/^\[[A-Za-z_]+\]\s*/', '', (string) $message);

        $this->log->write(LiveShopLog::SOURCE_PLUGINCORE, $message, $context, (string) $level);
    }
}
