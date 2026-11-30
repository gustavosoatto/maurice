<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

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
}
