<?php

declare(strict_types=1);

namespace Maurice\Message;

final readonly class ToolCall
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        public string $id,
        public string $name,
        public array $arguments = [],
    ) {}

    /**
     * @return array{id: string, type: string, function: array{name: string, arguments: string}}
     */
    public function toOpenAiArray(): array
    {
        $encoded = $this->arguments === []
            ? '{}'
            : json_encode($this->arguments, JSON_THROW_ON_ERROR);

        return [
            'id' => $this->id,
            'type' => 'function',
            'function' => [
                'name' => $this->name,
                'arguments' => $encoded,
            ],
        ];
    }
}
