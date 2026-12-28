<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout\Contract;

/**
 * Runs an adapter call with its output captured.
 *
 * The contract suites exercise real adapters, and an adapter is entitled to report what it did —
 * the reference implementations echo, a shop plugin's might write to stdout through its platform's
 * logger. Left alone, that output interleaves with PHPUnit's own and makes the suite unreadable,
 * so every call goes through here. Tests that care about what was reported use
 * {@see self::capturedOutputOf()} and assert on it.
 */
trait SilencesAdapterOutput
{
    /**
     * @template T
     * @param callable(): T $call
     * @return T The call's own return value; anything it printed is discarded.
     */
    protected function withoutOutput(callable $call): mixed
    {
        ob_start();

        try {
            return $call();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @param callable(): mixed $call
     * @return string Whatever the call printed.
     */
    protected function capturedOutputOf(callable $call): string
    {
        ob_start();

        try {
            $call();
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }
}
