<?php

declare(strict_types=1);

namespace Maurice\Tools;

use InvalidArgumentException;

final readonly class ListFilesTool implements ToolInterface
{
    private const array IGNORED = ['.', '..', '.git', 'vendor', 'node_modules', 'storage'];
    private const int DEFAULT_DEPTH = 2;
    private const int MAX_ALLOWED_DEPTH = 4;

    public function __construct(
        private SafePath $safePath,
        private int $maxEntries = 100,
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
                'description' => 'Lista arquivos e pastas em árvore dentro de um diretório relativo ao workspace, retornando caminhos relativos prontos para uso em list_files, search_files ou read_file.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'path' => [
                            'type' => 'string',
                            'description' => 'Diretório relativo (ex.: "." ou "src"). Padrão: ".".',
                        ],
                        'max_depth' => [
                            'type' => 'integer',
                            'description' => 'Profundidade máxima da árvore (1 a 4). Padrão: 2.',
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
        $rawDepth = $arguments['max_depth'] ?? self::DEFAULT_DEPTH;
        $maxDepth = is_numeric($rawDepth)
            ? max(1, min(self::MAX_ALLOWED_DEPTH, (int) $rawDepth))
            : self::DEFAULT_DEPTH;

        $resolved = $this->safePath->resolve($path);

        if (!is_dir($resolved)) {
            throw new InvalidArgumentException("O caminho '{$path}' não é um diretório.");
        }

        $normalized = trim(str_replace('\\', '/', $path), '/');
        $prefix = ($normalized === '' || $normalized === '.') ? '' : $normalized . '/';

        $items = [];
        $hasDeeperEntries = false;
        $truncated = false;

        $this->walk($resolved, $prefix, 1, $maxDepth, $items, $hasDeeperEntries, $truncated);

        if ($items === []) {
            return '(diretório vazio)';
        }

        $lines = $items;

        if ($hasDeeperEntries) {
            $lines[] = "[profundidade: {$maxDepth}+ — há subníveis não expandidos; chame list_files no subdiretório ou aumente max_depth]";
        }

        if ($truncated) {
            $lines[] = "[truncado em {$this->maxEntries}+ itens — filtre passando um subdiretório em path]";
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<string> $items
     */
    private function walk(
        string $dir,
        string $prefix,
        int $currentDepth,
        int $maxDepth,
        array &$items,
        bool &$hasDeeperEntries,
        bool &$truncated,
    ): void {
        $entries = $this->listVisibleEntries($dir);

        foreach ($entries as $entry) {
            if (count($items) >= $this->maxEntries) {
                $truncated = true;

                return;
            }

            $fullPath = $dir . DIRECTORY_SEPARATOR . $entry;
            $relative = $prefix . $entry;

            if (is_dir($fullPath)) {
                if ($currentDepth < $maxDepth) {
                    $items[] = $relative . '/';
                    $this->walk($fullPath, $relative . '/', $currentDepth + 1, $maxDepth, $items, $hasDeeperEntries, $truncated);
                } else {
                    $hasChildren = $this->listVisibleEntries($fullPath) !== [];
                    if ($hasChildren) {
                        $hasDeeperEntries = true;
                        $items[] = $relative . '/ (...)';
                    } else {
                        $items[] = $relative . '/';
                    }
                }
            } else {
                $items[] = $relative;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function listVisibleEntries(string $dir): array
    {
        $entries = scandir($dir);
        if ($entries === false) {
            throw new InvalidArgumentException("Não foi possível ler o diretório '{$dir}'.");
        }

        $visible = [];
        foreach ($entries as $entry) {
            if (!in_array($entry, self::IGNORED, true)) {
                $visible[] = $entry;
            }
        }

        sort($visible);

        return $visible;
    }
}
