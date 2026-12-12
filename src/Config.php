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
        public string $systemPrompt = 'Você é o Maurice, um assistente técnico conciso e direto que opera no workspace atual do usuário. Responda sempre em português do Brasil. Você tem acesso real aos arquivos do projeto via ferramentas (list_files, search_files, read_file). Ao investigar código ou arquitetura, encadeie ferramentas somente leitura (árvore, busca grep e leitura dos arquivos relevantes) até encontrar evidência real antes de responder — não peça confirmação intermediária e não afirme que algo não existe sem inspecionar o código.',
        public int $contextWindow = 4096,
        public int $maxOutputTokens = 1024,
        public float $compactUsageRatio = 0.85,
        public int $maxIterations = 12,
        public string $homeDir = '.maurice/home',
        public ?string $workspace = null,
    ) {}

    public static function fromEnv(): self
    {
        $defaults = new self();
        $baseUrl = self::env('MAURICE_BASE_URL') ?? $defaults->baseUrl;

        return new self(
            baseUrl: rtrim($baseUrl, '/') . '/',
            model: self::env('MAURICE_MODEL') ?? $defaults->model,
            timeout: is_numeric(self::env('MAURICE_TIMEOUT')) ? max(0, (int) self::env('MAURICE_TIMEOUT')) : $defaults->timeout,
            maxRetries: is_numeric(self::env('MAURICE_MAX_RETRIES')) ? max(0, (int) self::env('MAURICE_MAX_RETRIES')) : $defaults->maxRetries,
            systemPrompt: self::env('MAURICE_SYSTEM_PROMPT') ?? $defaults->systemPrompt,
            contextWindow: is_numeric(self::env('MAURICE_CONTEXT_WINDOW')) ? max(512, (int) self::env('MAURICE_CONTEXT_WINDOW')) : $defaults->contextWindow,
            maxOutputTokens: is_numeric(self::env('MAURICE_MAX_OUTPUT_TOKENS')) ? max(128, (int) self::env('MAURICE_MAX_OUTPUT_TOKENS')) : $defaults->maxOutputTokens,
            maxIterations: is_numeric(self::env('MAURICE_MAX_ITERATIONS')) ? max(1, (int) self::env('MAURICE_MAX_ITERATIONS')) : $defaults->maxIterations,
            homeDir: self::env('MAURICE_HOME') ?? $defaults->homeDir,
            workspace: self::env('MAURICE_WORKSPACE'),
        );
    }

    public function compactThreshold(): int
    {
        $inputBudget = max(256, $this->contextWindow - $this->maxOutputTokens);

        return (int) floor($inputBudget * $this->compactUsageRatio);
    }

    private static function env(string $key): ?string
    {
        $value = $_ENV[$key] ?? getenv($key);

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
