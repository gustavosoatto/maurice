<?php

declare(strict_types=1);

namespace Maurice;

final readonly class Config
{
    public function __construct(
        public string $baseUrl = 'http://127.0.0.1:11434/v1/',
        public string $model = 'qwen2.5:7b',
        public int $timeout = 120,
        public int $maxRetries = 2,
        public string $systemPrompt = 'Você é o Maurice, um assistente pessoal conciso e direto. Responda sempre em português do Brasil.',
        public int $contextWindow = 4096,
        public int $maxOutputTokens = 1024,
        public float $compactUsageRatio = 0.85,
    ) {}

    public static function fromEnv(): self
    {
        $defaults = new self();
        $baseUrl = trim((string) getenv('MAURICE_BASE_URL')) ?: $defaults->baseUrl;

        return new self(
            baseUrl: rtrim($baseUrl, '/') . '/',
            model: trim((string) getenv('MAURICE_MODEL')) ?: $defaults->model,
            timeout: is_numeric(getenv('MAURICE_TIMEOUT')) ? max(0, (int) getenv('MAURICE_TIMEOUT')) : $defaults->timeout,
            maxRetries: is_numeric(getenv('MAURICE_MAX_RETRIES')) ? max(0, (int) getenv('MAURICE_MAX_RETRIES')) : $defaults->maxRetries,
            systemPrompt: trim((string) getenv('MAURICE_SYSTEM_PROMPT')) ?: $defaults->systemPrompt,
            contextWindow: is_numeric(getenv('MAURICE_CONTEXT_WINDOW')) ? max(512, (int) getenv('MAURICE_CONTEXT_WINDOW')) : $defaults->contextWindow,
            maxOutputTokens: is_numeric(getenv('MAURICE_MAX_OUTPUT_TOKENS')) ? max(128, (int) getenv('MAURICE_MAX_OUTPUT_TOKENS')) : $defaults->maxOutputTokens,
        );
    }

    public function compactThreshold(): int
    {
        $inputBudget = max(256, $this->contextWindow - $this->maxOutputTokens);

        return (int) floor($inputBudget * $this->compactUsageRatio);
    }
}
