<?php

declare(strict_types=1);

namespace Maurice\Cli;

final readonly class Ansi
{
    public function __construct(
        public bool $enabled = true,
    ) {}

    /**
     * @param resource $stream
     */
    public static function forStream($stream): self
    {
        if (getenv('NO_COLOR') !== false) {
            return new self(false);
        }

        return new self(function_exists('stream_isatty') && @stream_isatty($stream));
    }

    public function bold(string $text): string
    {
        return $this->wrap('1', $text);
    }

    public function dim(string $text): string
    {
        return $this->wrap('2', $text);
    }

    public function cyan(string $text): string
    {
        return $this->wrap('36', $text);
    }

    public function green(string $text): string
    {
        return $this->wrap('32', $text);
    }

    public function yellow(string $text): string
    {
        return $this->wrap('33', $text);
    }

    public function red(string $text): string
    {
        return $this->wrap('31', $text);
    }

    public function magenta(string $text): string
    {
        return $this->wrap('35', $text);
    }

    public function gray(string $text): string
    {
        return $this->wrap('90', $text);
    }

    public function boldCyan(string $text): string
    {
        return $this->wrap('1;36', $text);
    }

    public function boldMagenta(string $text): string
    {
        return $this->wrap('1;35', $text);
    }

    public function boldRed(string $text): string
    {
        return $this->wrap('1;31', $text);
    }

    public function boldGreen(string $text): string
    {
        return $this->wrap('1;32', $text);
    }

    private function wrap(string $code, string $text): string
    {
        if (!$this->enabled || $text === '') {
            return $text;
        }

        return "\033[{$code}m{$text}\033[0m";
    }
}
