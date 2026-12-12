<?php

declare(strict_types=1);

namespace Maurice\Observability;

use DateTimeImmutable;

final class TraceLogger
{
    public function __construct(
        private readonly ?string $logFile = null,
        bool $truncate = false,
    ) {
        if ($truncate) {
            $this->reset();
        }
    }

    public function reset(): void
    {
        if ($this->logFile === null) {
            return;
        }

        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($this->logFile, '', LOCK_EX);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $event, array $context = []): void
    {
        if ($this->logFile === null) {
            return;
        }

        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $timestamp = (new DateTimeImmutable())->format('H:i:s.v');
        $json = json_encode(
            $context,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );

        $entry = sprintf("[%s] === %s ===\n%s\n\n", $timestamp, strtoupper($event), $json);

        file_put_contents($this->logFile, $entry, FILE_APPEND | LOCK_EX);
    }
}
