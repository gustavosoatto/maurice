<?php

declare(strict_types=1);

namespace Maurice\Tools;

use Maurice\Message\ToolCall;
use Throwable;

final class ToolRegistry
{
    /** @var array<string, ToolInterface> */
    private array $tools = [];

    public function __construct(ToolInterface ...$tools)
    {
        foreach ($tools as $tool) {
            $this->tools[$tool->name()] = $tool;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        return array_values(array_map(
            static fn (ToolInterface $tool): array => $tool->definition(),
            $this->tools,
        ));
    }

    public function execute(ToolCall $call): string
    {
        $tool = $this->tools[$call->name] ?? null;

        if ($tool === null) {
            return "Erro: ferramenta desconhecida '{$call->name}'.";
        }

        try {
            return $tool->execute($call->arguments);
        } catch (Throwable $e) {
            return "Erro ao executar '{$call->name}': {$e->getMessage()}";
        }
    }
}
