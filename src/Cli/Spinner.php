<?php

declare(strict_types=1);

namespace Maurice\Cli;

final class Spinner
{
    private const array FRAMES = ['⠋', '⠙', '⠹', '⠸', '⠼', '⠴', '⠦', '⠧', '⠇', '⠏'];

    /** @var resource */
    private $output;
    private ?int $childPid = null;

    /**
     * @param resource $output
     */
    public function __construct(
        $output,
        private readonly Ansi $ansi,
        private readonly bool $animated,
    ) {
        $this->output = $output;
    }

    public function __destruct()
    {
        $this->stop();
    }

    public function start(string $label = 'Pensando...'): void
    {
        if (!$this->animated || $this->childPid !== null) {
            return;
        }

        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            return;
        }

        fflush($this->output);
        $pid = pcntl_fork();

        if ($pid === -1) {
            return;
        }

        if ($pid === 0) {
            $this->runChildLoop($label);
        }

        $this->childPid = $pid;
    }

    public function stop(): void
    {
        if ($this->childPid === null) {
            return;
        }

        $pid = $this->childPid;
        $this->childPid = null;

        if (function_exists('posix_kill')) {
            @posix_kill($pid, SIGTERM);
        }

        if (function_exists('pcntl_waitpid')) {
            @pcntl_waitpid($pid, $status);
        }

        // Limpa a linha do spinner
        @fwrite($this->output, "\r\033[2K");
        @fflush($this->output);
    }

    public function isRunning(): bool
    {
        return $this->childPid !== null;
    }

    private function runChildLoop(string $label): never
    {
        $startedAt = microtime(true);
        $frameIndex = 0;
        $frameCount = count(self::FRAMES);

        while (true) {
            $elapsed = microtime(true) - $startedAt;
            $frame = self::FRAMES[$frameIndex % $frameCount];
            $timer = $elapsed >= 1.0 ? sprintf(' %.1fs', $elapsed) : '';

            $line = sprintf(
                "\r\033[2K  %s %s%s",
                $this->ansi->cyan($frame),
                $this->ansi->dim($label),
                $this->ansi->gray($timer),
            );

            @fwrite($this->output, $line);
            @fflush($this->output);

            $frameIndex++;
            usleep(80_000);
        }
    }
}
