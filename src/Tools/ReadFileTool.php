<?php

declare(strict_types=1);

namespace Maurice\Tools;

use InvalidArgumentException;

final readonly class ReadFileTool implements ToolInterface
{
    public function __construct(
        private SafePath $safePath,
        private int $maxBytes = 8192,
    ) {}

    public function name(): string
    {
        return 'read_file';
    }

    public function definition(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => 'Lê o conteúdo de um arquivo de texto dentro do workspace do projeto.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => 'Caminho relativo do arquivo (ex.: "composer.json" ou "src/Config.php").',
                        ],
                    ],
                    'required' => ['path'],
                ],
            ],
        ];
    }

    public function execute(array $arguments): string
    {
        $path = $arguments['path'] ?? null;
        if (!is_string($path) || trim($path) === '') {
            throw new InvalidArgumentException('Parâmetro obrigatório "path" não informado.');
        }

        $resolved = $this->safePath->resolve($path);

        if (!is_file($resolved) || !is_readable($resolved)) {
            throw new InvalidArgumentException("O caminho '{$path}' não é um arquivo legível.");
        }

        $content = file_get_contents($resolved, false, null, 0, $this->maxBytes + 1);
        if ($content === false) {
            throw new InvalidArgumentException("Não foi possível ler o arquivo '{$path}'.");
        }

        if (strlen($content) > $this->maxBytes) {
            return substr($content, 0, $this->maxBytes) . "\n\n[... truncado em {$this->maxBytes} bytes ...]";
        }

        return $content;
    }
}
