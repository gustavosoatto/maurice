<?php

declare(strict_types=1);

namespace Maurice\Tools;

use InvalidArgumentException;

final readonly class SearchFilesTool implements ToolInterface
{
    private const array IGNORED = ['.', '..', '.git', 'vendor', 'node_modules', 'storage'];
    private const int MAX_FILE_BYTES = 524_288; // 512 KB

    public function __construct(
        private SafePath $safePath,
        private int $maxMatches = 30,
    ) {}

    public function name(): string
    {
        return 'search_files';
    }

    public function definition(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => 'Busca um texto (case-insensitive, estilo grep) nos arquivos do workspace e retorna "caminho:linha: trecho".',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => [
                            'type' => 'string',
                            'description' => 'Texto ou símbolo a buscar (ex.: "compactThreshold", "ChatUiInterface", "pcntl_fork").',
                        ],
                        'path' => [
                            'type' => 'string',
                            'description' => 'Diretório ou arquivo relativo onde buscar (ex.: "src"). Padrão: ".".',
                        ],
                    ],
                    'required' => ['query'],
                ],
            ],
        ];
    }

    public function execute(array $arguments): string
    {
        $query = is_string($arguments['query'] ?? null) ? trim($arguments['query']) : '';
        if ($query === '') {
            throw new InvalidArgumentException('Parâmetro obrigatório "query" ausente ou vazio.');
        }

        $path = is_string($arguments['path'] ?? null) && trim($arguments['path']) !== '' ? $arguments['path'] : '.';
        $resolved = $this->safePath->resolve($path);

        $normalized = trim(str_replace('\\', '/', $path), '/');
        $prefix = ($normalized === '' || $normalized === '.') ? '' : $normalized;

        $matches = [];
        $hasMore = false;

        if (is_file($resolved)) {
            $this->searchFile($resolved, $prefix !== '' ? $prefix : basename($resolved), $query, $matches, $hasMore);
        } elseif (is_dir($resolved)) {
            $dirPrefix = $prefix === '' ? '' : $prefix . '/';
            $this->walkDir($resolved, $dirPrefix, $query, $matches, $hasMore);
        } else {
            throw new InvalidArgumentException("Caminho inválido para busca: '{$path}'.");
        }

        if ($matches === []) {
            return "Nenhuma ocorrência encontrada para \"{$query}\" em \"{$path}\".";
        }

        if ($hasMore) {
            $matches[] = "[{$this->maxMatches}+ ocorrências — refine query ou filtre por path]";
        }

        return implode("\n", $matches);
    }

    /**
     * @param list<string> $matches
     */
    private function walkDir(
        string $dir,
        string $prefix,
        string $query,
        array &$matches,
        bool &$hasMore,
    ): void {
        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }

        sort($entries);

        foreach ($entries as $entry) {
            if ($hasMore) {
                return;
            }

            if (in_array($entry, self::IGNORED, true)) {
                continue;
            }

            $fullPath = $dir . DIRECTORY_SEPARATOR . $entry;
            $relative = $prefix . $entry;

            if (is_dir($fullPath)) {
                $this->walkDir($fullPath, $relative . '/', $query, $matches, $hasMore);
            } elseif (is_file($fullPath)) {
                $this->searchFile($fullPath, $relative, $query, $matches, $hasMore);
            }
        }
    }

    /**
     * @param list<string> $matches
     */
    private function searchFile(
        string $fullPath,
        string $relativePath,
        string $query,
        array &$matches,
        bool &$hasMore,
    ): void {
        $size = filesize($fullPath);
        if ($size === false || $size === 0 || $size > self::MAX_FILE_BYTES) {
            return;
        }

        $content = file_get_contents($fullPath);
        if ($content === false || str_contains($content, "\0")) {
            return;
        }

        $lines = explode("\n", $content);
        foreach ($lines as $index => $line) {
            if (mb_stripos($line, $query) === false) {
                continue;
            }

            if (count($matches) >= $this->maxMatches) {
                $hasMore = true;

                return;
            }

            $snippet = trim($line);
            if (mb_strlen($snippet) > 140) {
                $snippet = mb_substr($snippet, 0, 140) . '…';
            }

            $lineNumber = $index + 1;
            $matches[] = "{$relativePath}:{$lineNumber}: {$snippet}";
        }
    }
}
