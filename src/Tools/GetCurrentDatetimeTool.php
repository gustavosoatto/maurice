<?php

declare(strict_types=1);

namespace Maurice\Tools;

use DateTimeImmutable;
use DateTimeZone;

final readonly class GetCurrentDatetimeTool implements ToolInterface
{
    public function __construct(
        private string $timezone = 'America/Sao_Paulo',
    ) {}

    public function name(): string
    {
        return 'get_current_datetime';
    }

    public function definition(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => 'Retorna a data e hora atual do sistema com fuso horário.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => (object) [],
                    'required' => [],
                ],
            ],
        ];
    }

    public function execute(array $arguments): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($this->timezone)))->format(DATE_ATOM);
    }
}
