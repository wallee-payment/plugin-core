<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Log;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\LoggerInterface;

class LoggerInterfaceTest extends TestCase
{
    /**
     * Runs in a separate PHP process with an autoloader that only knows PluginCore's own
     * classes and refuses every Psr\* class, as on a server that installs only declared
     * dependencies. A plain logger implementing the fallback interface must be accepted
     * by a service, which wraps it in DomainAwareLogger.
     */
    private const SCRIPT_WITHOUT_PSR_LOG = <<<'PHP'
        <?php

        declare(strict_types=1);

        $src = $argv[1];

        spl_autoload_register(static function (string $class) use ($src): void {
            if (str_starts_with($class, 'Psr\\')) {
                return;
            }
            $prefix = 'Wallee\\PluginCore\\';
            if (str_starts_with($class, $prefix)) {
                $file = $src . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });

        use Wallee\PluginCore\LineItem\LineItemConsistencyService;
        use Wallee\PluginCore\Log\LoggerInterface;
        use Wallee\PluginCore\Settings\Settings;

        final class PlainLogger implements LoggerInterface
        {
            /** @var list<string> */
            public array $messages = [];

            public function emergency(string|\Stringable $message, array $context = []): void { $this->log('emergency', $message, $context); }
            public function alert(string|\Stringable $message, array $context = []): void { $this->log('alert', $message, $context); }
            public function critical(string|\Stringable $message, array $context = []): void { $this->log('critical', $message, $context); }
            public function error(string|\Stringable $message, array $context = []): void { $this->log('error', $message, $context); }
            public function warning(string|\Stringable $message, array $context = []): void { $this->log('warning', $message, $context); }
            public function notice(string|\Stringable $message, array $context = []): void { $this->log('notice', $message, $context); }
            public function info(string|\Stringable $message, array $context = []): void { $this->log('info', $message, $context); }
            public function debug(string|\Stringable $message, array $context = []): void { $this->log('debug', $message, $context); }

            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $this->messages[] = $level . ': ' . $message;
            }
        }

        $plain = new PlainLogger();

        // The service only needs to be built; its settings are never read here.
        $settings = (new ReflectionClass(Settings::class))->newInstanceWithoutConstructor();
        new LineItemConsistencyService($settings, $plain);

        // The wrapper the service builds must forward to the plain logger.
        $wrapped = new Wallee\PluginCore\Log\DomainAwareLogger(
            $plain,
            new Wallee\PluginCore\Log\LogContext(domain: 'test'),
        );
        $wrapped->info('loaded');

        if (interface_exists(\Psr\Log\LoggerInterface::class)) {
            exit("psr/log was loaded\n");
        }
        if (in_array(\Stringable::class, class_implements($plain), true)) {
            exit("the logger was required to be Stringable\n");
        }

        echo implode("\n", $plain->messages);
        PHP;

    public function testPluginCoreLoadsWithoutPsrLog(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'plugincore-no-psr-log-');
        $this->assertNotFalse($script);
        file_put_contents($script, self::SCRIPT_WITHOUT_PSR_LOG);

        try {
            exec(
                escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' '
                . escapeshellarg(dirname(__DIR__, 2) . '/src') . ' 2>&1',
                $output,
                $exitCode,
            );
        } finally {
            unlink($script);
        }

        $this->assertSame(0, $exitCode, implode("\n", $output));
        $this->assertSame(['info: [Test] loaded'], $output);
    }

    public function testWithPsrLogInstalledItExtendsThePsr3Interface(): void
    {
        $this->assertTrue(interface_exists(\Psr\Log\LoggerInterface::class));
        $this->assertContains(\Psr\Log\LoggerInterface::class, class_implements(LoggerInterface::class) ?: []);
    }
}
