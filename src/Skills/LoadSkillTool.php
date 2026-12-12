<?php

declare(strict_types=1);

namespace Maurice\Skills;

use InvalidArgumentException;
use Maurice\Tools\ToolInterface;

final readonly class LoadSkillTool implements ToolInterface
{
    public function __construct(
        private SkillRegistry $registry,
    ) {}

    public function name(): string
    {
        return 'load_skill';
    }

    public function definition(): array
    {
        $names = array_map(static fn (Skill $s): string => $s->name, $this->registry->all());
        $hint = $names === [] ? '' : ' Disponíveis: ' . implode(', ', $names) . '.';

        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => 'Carrega as instruções detalhadas de uma skill sob demanda.' . $hint,
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'description' => 'Nome exato da skill a carregar.',
                        ],
                    ],
                    'required' => ['name'],
                ],
            ],
        ];
    }

    public function execute(array $arguments): string
    {
        $name = is_string($arguments['name'] ?? null) ? trim($arguments['name']) : '';
        if ($name === '') {
            throw new InvalidArgumentException('Parâmetro obrigatório "name" ausente ou vazio.');
        }

        return $this->registry->load($name);
    }
}
