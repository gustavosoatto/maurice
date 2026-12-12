<?php

declare(strict_types=1);

namespace Maurice\Skills;

use InvalidArgumentException;

final class SkillRegistry
{
    /** @var array<string, Skill> */
    private array $skills = [];

    /**
     * @param array<int|string, string> $skillDirectories Diretórios em ordem de precedência crescente.
     *                                                    Chaves string definem o escopo (ex.: 'system', 'project').
     */
    public function __construct(array $skillDirectories = [])
    {
        foreach ($skillDirectories as $scope => $dir) {
            $resolvedScope = is_string($scope) ? $scope : 'project';
            $this->discoverFromDirectory($dir, $resolvedScope);
        }

        ksort($this->skills);
    }

    /**
     * @return list<Skill>
     */
    public function all(): array
    {
        return array_values($this->skills);
    }

    public function isEmpty(): bool
    {
        return $this->skills === [];
    }

    public function has(string $name): bool
    {
        return isset($this->skills[$name]);
    }

    public function load(string $name): string
    {
        $skill = $this->skills[$name] ?? null;

        if ($skill === null) {
            $available = $this->skills === [] ? '(nenhuma)' : implode(', ', array_keys($this->skills));
            throw new InvalidArgumentException("Skill desconhecida '{$name}'. Disponíveis: {$available}.");
        }

        $raw = file_get_contents($skill->path);
        if ($raw === false) {
            throw new InvalidArgumentException("Não foi possível ler a skill '{$name}'.");
        }

        return self::stripFrontmatter($raw);
    }

    public function renderCatalog(): string
    {
        if ($this->skills === []) {
            return '';
        }

        $lines = [
            'Skills disponíveis (chame load_skill com o nome antes de executar tarefas correspondentes):',
        ];

        foreach ($this->skills as $skill) {
            $lines[] = "- {$skill->name}: {$skill->description}";
        }

        return implode("\n", $lines);
    }

    private function discoverFromDirectory(string $baseDir, string $scope): void
    {
        if (!is_dir($baseDir)) {
            return;
        }

        $entries = scandir($baseDir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $skillFile = rtrim($baseDir, DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . $entry
                . DIRECTORY_SEPARATOR . 'SKILL.md';

            if (!is_file($skillFile)) {
                continue;
            }

            $raw = file_get_contents($skillFile);
            if ($raw === false) {
                continue;
            }

            $meta = self::parseFrontmatter($raw);
            $name = $meta['name'] ?? $entry;
            $description = $meta['description'] ?? '';

            if ($name === '' || $description === '') {
                continue;
            }

            $this->skills[$name] = new Skill($name, $description, $skillFile, $scope);
        }
    }

    /**
     * @return array<string, string>
     */
    private static function parseFrontmatter(string $content): array
    {
        if (preg_match('/\A---\R(.*?)\R---/s', $content, $matches) !== 1) {
            return [];
        }

        $meta = [];
        foreach (preg_split('/\R/', $matches[1]) ?: [] as $line) {
            if (preg_match('/^\s*([a-zA-Z0-9_-]+)\s*:\s*(.+?)\s*$/', $line, $kv) === 1) {
                $meta[strtolower($kv[1])] = trim($kv[2], " \t\"'");
            }
        }

        return $meta;
    }

    private static function stripFrontmatter(string $content): string
    {
        $stripped = preg_replace('/\A---\R.*?\R---\R*/s', '', $content);

        return trim($stripped ?? $content);
    }
}
