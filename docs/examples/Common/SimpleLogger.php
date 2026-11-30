<?php

namespace Wallee\PluginCore\Examples\Common;

use Wallee\PluginCore\Log\LoggerInterface;

// 📖 Concept documentation: See docs/examples/Common/README.md

/**
 * A simple logger implementation that outputs to stdout.
 *
 * Debug messages are hidden by default; pass `debug: true` to show them.
 */
class SimpleLogger implements LoggerInterface
{
    public function __construct(private readonly bool $debug = false)
    {
    }

    public function emergency(\Stringable|string $message, array $context = []): void
    {
        $this->log('EMERGENCY', $message, $context);
    }

    public function alert(\Stringable|string $message, array $context = []): void
    {
        $this->log('ALERT', $message, $context);
    }

    public function critical(\Stringable|string $message, array $context = []): void
    {
        $this->log('CRITICAL', $message, $context);
    }

    public function error(\Stringable|string $message, array $context = []): void
    {
        $this->log('ERROR', $message, $context);
    }

    public function warning(\Stringable|string $message, array $context = []): void
    {
        $this->log('WARNING', $message, $context);
    }

    public function notice(\Stringable|string $message, array $context = []): void
    {
        $this->log('NOTICE', $message, $context);
    }

    public function info(\Stringable|string $message, array $context = []): void
    {
        $this->log('INFO', $message, $context);
    }

    public function debug(\Stringable|string $message, array $context = []): void
    {
        if ($this->debug) {
            $this->log('DEBUG', $message, $context);
        }
    }

    /**
     * Standard implementation of PSR-3 log method with mixed level type.
     */
    public function log(mixed $level, \Stringable|string $message, array $context = [],): void
    {
        $ctx = empty($context) ? '' : ' ' . json_encode($context);
        echo "[$level] $message$ctx\n";
    }

    public function __toString(): string
    {
        return self::class;
    }
}
