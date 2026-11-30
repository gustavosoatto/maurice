<?php

declare(strict_types=1);

namespace Maurice\Tools;

interface ToolInterface
{
    public function name(): string;

    /**
     * Schema no formato OpenAI ("tools").
     *
     * @return array<string, mixed>
     */
    public function definition(): array;

    /**
     * @param array<string, mixed> $arguments
     */
    public function execute(array $arguments): string;
}
