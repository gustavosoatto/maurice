<?php

declare(strict_types=1);

namespace Maurice\Prompt;

use Maurice\Skills\SkillRegistry;

final readonly class PromptAssembler
{
    public function __construct(
        private string $basePrompt,
        private ?string $globalAgentsFile = null,
        private ?string $projectAgentsFile = null,
        private ?SkillRegistry $skills = null,
    ) {}

    public function assemble(): string
    {
        $sections = [trim($this->basePrompt)];

        $global = $this->readOptionalFile($this->globalAgentsFile);
        if ($global !== null) {
            $sections[] = "## Instruções globais\n{$global}";
        }

        $project = $this->readOptionalFile($this->projectAgentsFile);
        if ($project !== null) {
            $sections[] = "## Instruções do projeto\n{$project}";
        }

        $catalog = $this->skills?->renderCatalog() ?? '';
        if ($catalog !== '') {
            $sections[] = $catalog;
        }

        return implode("\n\n", array_filter($sections, static fn (string $s): bool => $s !== ''));
    }

    private function readOptionalFile(?string $path): ?string
    {
        if ($path === null || $path === '' || !is_file($path)) {
            return null;
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }

        $trimmed = trim($content);

        return $trimmed === '' ? null : $trimmed;
    }
}
