<?php

declare(strict_types=1);

namespace Maurice\Tools;

use InvalidArgumentException;

final readonly class ListFilesTool implements ToolInterface
{
    private const array IGNORED = ['.', '..', '.git', 'vendor', 'node_modules'];

    public function __construct(
        private SafePath $safePath,
    ) {}

    public function name(): string
    {
        return 'list_files';
    }

    public function definition(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => 'Lista arquivos e pastas dentro de um diretório relativo ao workspace do projeto.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => 'Diretório relativo (ex.: "." ou "src"). Padrão: ".".',
                        ],
                    ],
                    'required' => [],
                ],
            ],
        ];
    }

    public function execute(array $arguments): string
    {
        $path = is_string($arguments['path'] ?? null) ? $arguments['path'] : '.';
        $resolved = $this->safePath->resolve($path);

        if (!is_dir($resolved)) {
            throw new InvalidArgumentException("O caminho '{$path}' não é um diretório.");
        }

        $entries = scandir($resolved);
        if ($entries === false) {
            throw new InvalidArgumentException("Não foi possível ler o diretório '{$path}'.");
        }

        $items = [];
        foreach ($entries as $entry) {
            if (in_array($entry, self::IGNORED, true)) {
                continue;
            }

            $fullPath = $resolved . DIRECTORY_SEPARATOR . $entry;
            $items[] = is_dir($fullPath) ? $entry . '/' : $entry;
        }

        sort($items);

        return $items === [] ? '(diretório vazio)' : implode("\n", $items);
    }
}
