<?php

namespace App\Command;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AdminPasswordPrompt
{
    // Stay below the canonical line limit of the supported Linux terminal.
    public const MAX_BYTES = 1024;

    private ?string $terminalState = null;

    public function isAvailable(InputInterface $input): bool
    {
        return $input->isInteractive()
            && (!$input instanceof StreamableInputInterface || null === $input->getStream())
            && \PHP_OS_FAMILY === 'Linux'
            && [] !== self::interruptSignals()
            && \function_exists('proc_open')
            && \function_exists('stream_select')
            && \function_exists('stream_isatty')
            && stream_isatty(\STDIN);
    }

    /** @return list<int> */
    public static function interruptSignals(): array
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('pcntl_signal_get_handler')
            || !\function_exists('pcntl_async_signals') || !\function_exists('pcntl_sigprocmask')) {
            return [];
        }

        $names = ['SIGINT', 'SIGQUIT', 'SIGTERM', 'SIGHUP', 'SIGTSTP', 'SIGUSR1', 'SIGUSR2', 'SIGALRM'];
        foreach ([...$names, 'SIG_BLOCK', 'SIG_SETMASK'] as $name) {
            if (!\defined($name)) {
                return [];
            }
        }

        return array_map('constant', $names);
    }

    /** @return array{string, string} */
    public function readPair(OutputInterface $output): array
    {
        $state = $this->stty('-g');
        if (null === $state || '' === $state) {
            throw new \RuntimeException('Impossible de lire la configuration du terminal.');
        }

        $this->terminalState = $state;

        try {
            $this->disableEcho();
            $settings = $this->stty('-a');
            if (null === $settings || !preg_match('/(?:^|[\s;])-echo(?=[\s;]|$)/', $settings)
                || !preg_match('/(?:^|[\s;])-echonl(?=[\s;]|$)/', $settings)) {
                throw new \RuntimeException('Impossible de confirmer le masquage.');
            }

            return [
                $this->readLine($output, 'Mot de passe : '),
                $this->readLine($output, 'Confirmez le mot de passe : '),
            ];
        } finally {
            if (!$this->restore()) {
                throw new \RuntimeException('Impossible de restaurer le terminal.');
            }
        }
    }

    public function restore(): bool
    {
        if (null === $this->terminalState) {
            return true;
        }

        if (null === $this->stty($this->terminalState)) {
            return false;
        }

        $this->terminalState = null;

        return true;
    }

    private function disableEcho(): void
    {
        // Defer restoration by a signal handler until the stty child has finished.
        if (!pcntl_sigprocmask(\SIG_BLOCK, self::interruptSignals(), $previousMask)) {
            throw new \RuntimeException('Impossible de protéger la configuration du terminal.');
        }

        try {
            if (null === $this->stty('-echo', '-echonl', 'icanon', 'isig')) {
                throw new \RuntimeException('Impossible de désactiver l’écho.');
            }
        } finally {
            if (!pcntl_sigprocmask(\SIG_SETMASK, $previousMask)) {
                throw new \RuntimeException('Impossible de restaurer le masque des signaux.');
            }
        }
    }

    private function readLine(OutputInterface $output, string $label): string
    {
        $output->write($label);
        $read = [\STDIN];
        $write = $except = null;
        // Wait outside fgets(), whose blocking read can be restarted after a signal.
        if (1 !== @stream_select($read, $write, $except, null)) {
            throw new \RuntimeException('Saisie interrompue.');
        }

        $line = fgets(\STDIN, self::MAX_BYTES + 2);
        $output->writeln('');

        if (false === $line || !str_ends_with($line, "\n")) {
            throw new \RuntimeException('Saisie interrompue ou trop longue.');
        }

        return substr($line, 0, -1);
    }

    private function stty(string ...$arguments): ?string
    {
        $process = @proc_open(
            ['stty', ...$arguments],
            [\STDIN, ['pipe', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!\is_resource($process)) {
            return null;
        }

        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return 0 === proc_close($process) && false !== $result ? trim($result) : null;
    }
}
