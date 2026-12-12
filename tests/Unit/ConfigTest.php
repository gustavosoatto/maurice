<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Dotenv\Dotenv;
use Maurice\Config;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    public function testComputesCompactThresholdFromContextWindowBudget(): void
    {
        $defaultConfig = new Config(contextWindow: 4096, maxOutputTokens: 1024, compactUsageRatio: 0.85);
        self::assertSame(2611, $defaultConfig->compactThreshold());

        $largeContext = new Config(contextWindow: 16384, maxOutputTokens: 2048, compactUsageRatio: 0.85);
        self::assertSame(12185, $largeContext->compactThreshold());
    }

    public function testLoadsValuesFromDotenvFile(): void
    {
        $dir = sys_get_temp_dir() . '/maurice-dotenv-' . uniqid('', true);
        mkdir($dir, 0775, true);
        file_put_contents($dir . '/.env', <<<'ENV'
MAURICE_BASE_URL=http://127.0.0.1:8080/v1
MAURICE_MODEL=qwen3.5:4b
MAURICE_CONTEXT_WINDOW=8192
MAURICE_MAX_OUTPUT_TOKENS=2048
MAURICE_MAX_ITERATIONS=15
MAURICE_HOME=/tmp/maurice-home
MAURICE_WORKSPACE=/tmp/maurice-sandbox
MAURICE_SYSTEM_PROMPT="Assistente customizado"
ENV);

        $keys = [
            'MAURICE_BASE_URL',
            'MAURICE_MODEL',
            'MAURICE_CONTEXT_WINDOW',
            'MAURICE_MAX_OUTPUT_TOKENS',
            'MAURICE_MAX_ITERATIONS',
            'MAURICE_HOME',
            'MAURICE_WORKSPACE',
            'MAURICE_SYSTEM_PROMPT',
        ];
        $backup = [];
        foreach ($keys as $key) {
            $backup[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key]);
        }

        try {
            Dotenv::createMutable($dir)->load();
            $config = Config::fromEnv();

            self::assertSame('http://127.0.0.1:8080/v1/', $config->baseUrl);
            self::assertSame('qwen3.5:4b', $config->model);
            self::assertSame(8192, $config->contextWindow);
            self::assertSame(2048, $config->maxOutputTokens);
            self::assertSame(15, $config->maxIterations);
            self::assertSame('/tmp/maurice-home', $config->homeDir);
            self::assertSame('/tmp/maurice-sandbox', $config->workspace);
            self::assertSame('Assistente customizado', $config->systemPrompt);
        } finally {
            foreach ($keys as $key) {
                if ($backup[$key] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $backup[$key];
                }
            }
            @unlink($dir . '/.env');
            @rmdir($dir);
        }
    }
}
