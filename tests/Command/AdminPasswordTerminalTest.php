<?php

namespace App\Tests\Command;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class AdminPasswordTerminalTest extends TestCase
{
    #[DataProvider('terminalScenarios')]
    public function testCommandInTerminal(string $scenario): void
    {
        if (\PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('These pseudo-terminal tests need Linux.');
        }

        if (!\function_exists('pcntl_signal') && !\in_array($scenario, ['no-pcntl', 'no-signal-mask', 'no-proc-open', 'redirected', 'no-interaction'], true)) {
            self::markTestSkipped('This terminal scenario needs PHP CLI with pcntl.');
        }

        $console = 'no-pcntl' === $scenario ? dirname(__DIR__, 2).'/bin/console' : __DIR__.'/admin-pty-command.php';
        $process = new Process(
            ['python3', __DIR__.'/admin-pty.py', \PHP_BINARY, $console, $scenario],
            env: ['APP_ENV' => 'test', 'APP_DEBUG' => '0'],
            timeout: 15,
        );
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
    }

    public static function terminalScenarios(): iterable
    {
        yield 'two hidden inputs' => ['success'];
        yield 'interruption restores echo' => ['interrupt'];
        yield 'end of input restores echo' => ['eof'];
        yield 'failed masking' => ['masking-unavailable'];
        yield 'stty success without masking' => ['masking-ineffective'];
        yield 'redirected input' => ['redirected'];
        yield 'non-interactive mode' => ['no-interaction'];
        yield 'pcntl unavailable' => ['no-pcntl'];
        yield 'signal masking unavailable' => ['no-signal-mask'];
        yield 'process execution unavailable' => ['no-proc-open'];
    }
}
