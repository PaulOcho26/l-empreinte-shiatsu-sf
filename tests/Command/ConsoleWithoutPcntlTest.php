<?php

namespace App\Tests\Command;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ConsoleWithoutPcntlTest extends TestCase
{
    public function testContainerAndDoctrineCommandCanStartWithoutPcntl(): void
    {
        $project = dirname(__DIR__, 2);
        // Some CLI builds link pcntl statically. Disable its functions there.
        $php = [\PHP_BINARY];
        if (\extension_loaded('pcntl')) {
            array_push($php, '-d', 'disable_functions=pcntl_signal,pcntl_signal_get_handler,pcntl_async_signals,pcntl_sigprocmask');
        }

        $environment = ['APP_ENV' => 'test', 'APP_DEBUG' => '0'];
        $probe = new Process([...$php, '-r', <<<'CODE'
            require 'vendor/autoload.php';
            (new ReflectionClass(App\Command\AdminPasswordPrompt::class))->getConstants();
            exit(function_exists('pcntl_signal') || [] !== App\Command\AdminPasswordPrompt::interruptSignals() ? 1 : 0);
            CODE], $project, $environment);
        $probe->run();
        self::assertTrue($probe->isSuccessful(), $probe->getErrorOutput());

        $console = new Process([...$php, 'bin/console', 'dbal:run-sql', '--help'], $project, $environment);
        $console->run();
        self::assertTrue($console->isSuccessful(), $console->getErrorOutput());
        self::assertStringContainsString('dbal:run-sql', $console->getOutput());
    }
}
