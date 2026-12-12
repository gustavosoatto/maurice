<?php

declare(strict_types=1);

namespace Maurice;

use InvalidArgumentException;

final readonly class ConfigStore
{
    /** @var array<string, string> */
    public const array KEY_MAP = [
        'base_url' => 'MAURICE_BASE_URL',
        'model' => 'MAURICE_MODEL',
        'timeout' => 'MAURICE_TIMEOUT',
        'max_retries' => 'MAURICE_MAX_RETRIES',
        'context_window' => 'MAURICE_CONTEXT_WINDOW',
        'max_output_tokens' => 'MAURICE_MAX_OUTPUT_TOKENS',
        'max_iterations' => 'MAURICE_MAX_ITERATIONS',
        'system_prompt' => 'MAURICE_SYSTEM_PROMPT',
        'home_dir' => 'MAURICE_HOME',
        'workspace' => 'MAURICE_WORKSPACE',
    ];

    /** @var array<string, int> */
    private const array INT_MIN_VALUES = [
        'MAURICE_TIMEOUT' => 0,
        'MAURICE_MAX_RETRIES' => 0,
        'MAURICE_CONTEXT_WINDOW' => 512,
        'MAURICE_MAX_OUTPUT_TOKENS' => 128,
        'MAURICE_MAX_ITERATIONS' => 1,
    ];

    public function __construct(
        private string $envPath,
    ) {}

    /**
     * @return array{envKey: string, value: string}
     */
    public function set(string $key, string $value): array
    {
        $envKey = $this->resolveKey($key);
        $normalizedValue = $this->validateValue($envKey, trim($value));

        $lines = $this->readLines();
        $formatted = $this->formatLine($envKey, $normalizedValue);
        $updated = false;

        foreach ($lines as $i => $line) {
            if (preg_match('/^\s*' . preg_quote($envKey, '/') . '\s*=/', $line) === 1) {
                $lines[$i] = $formatted;
                $updated = true;
                break;
            }
        }

        if (!$updated) {
            $lines[] = $formatted;
        }

        $this->writeLines($lines);
        $_ENV[$envKey] = $normalizedValue;
        putenv("{$envKey}={$normalizedValue}");

        return ['envKey' => $envKey, 'value' => $normalizedValue];
    }

    public function unset(string $key): string
    {
        $envKey = $this->resolveKey($key);
        $lines = $this->readLines();

        $filtered = array_values(array_filter(
            $lines,
            static fn (string $line): bool => preg_match('/^\s*' . preg_quote($envKey, '/') . '\s*=/', $line) !== 1,
        ));

        $this->writeLines($filtered);
        unset($_ENV[$envKey]);
        putenv($envKey);

        return $envKey;
    }

    private function resolveKey(string $key): string
    {
        $lower = strtolower(trim($key));
        if (isset(self::KEY_MAP[$lower])) {
            return self::KEY_MAP[$lower];
        }

        $upper = strtoupper(trim($key));
        if (in_array($upper, self::KEY_MAP, true)) {
            return $upper;
        }

        $allowed = implode(', ', array_keys(self::KEY_MAP));
        throw new InvalidArgumentException("Chave desconhecida '{$key}'. Chaves válidas: {$allowed}.");
    }

    private function validateValue(string $envKey, string $value): string
    {
        if ($value === '') {
            throw new InvalidArgumentException("Valor não pode ser vazio para {$envKey}. Use /config unset para remover.");
        }

        if (isset(self::INT_MIN_VALUES[$envKey])) {
            if (!preg_match('/^\d+$/', $value)) {
                throw new InvalidArgumentException("{$envKey} exige um número inteiro.");
            }

            $int = (int) $value;
            $min = self::INT_MIN_VALUES[$envKey];
            if ($int < $min) {
                throw new InvalidArgumentException("{$envKey} deve ser no mínimo {$min}.");
            }

            return (string) $int;
        }

        return $value;
    }

    private function formatLine(string $envKey, string $value): string
    {
        if (preg_match('/[\s#"\']/', $value) === 1) {
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

            return "{$envKey}=\"{$escaped}\"";
        }

        return "{$envKey}={$value}";
    }

    /**
     * @return list<string>
     */
    private function readLines(): array
    {
        if (!is_file($this->envPath)) {
            return [];
        }

        $content = file_get_contents($this->envPath);
        if ($content === false || $content === '') {
            return [];
        }

        return explode("\n", rtrim($content, "\r\n"));
    }

    /**
     * @param list<string> $lines
     */
    private function writeLines(array $lines): void
    {
        $content = $lines === [] ? '' : implode("\n", $lines) . "\n";
        file_put_contents($this->envPath, $content, LOCK_EX);
    }
}
