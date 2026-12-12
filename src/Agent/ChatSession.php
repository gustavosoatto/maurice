<?php

declare(strict_types=1);

namespace Maurice\Agent;

use InvalidArgumentException;
use Maurice\Config;
use Maurice\ConfigStore;
use Maurice\Llm\LlmException;
use Maurice\Message\ToolCall;
use Maurice\Skills\SkillRegistry;
use Maurice\Tools\ToolRegistry;
use Maurice\Ui\ChatUiInterface;

final class ChatSession
{
    public function __construct(
        private Config $config,
        private readonly Conversation $conversation,
        private readonly AgentLoop $agentLoop,
        private readonly ?ContextCompactor $compactor = null,
        private readonly ?ConfigStore $configStore = null,
        private readonly ?SkillRegistry $skills = null,
        private readonly ?ToolRegistry $tools = null,
    ) {}

    /**
     * Processa uma entrada do usuário (comando ou mensagem) e notifica a UI.
     *
     * @return bool false quando a sessão deve ser encerrada (/exit), true para continuar.
     */
    public function handleInput(string $rawInput, ChatUiInterface $ui): bool
    {
        $input = trim($rawInput);

        if ($input === '') {
            return true;
        }

        if ($input === '/exit') {
            $ui->onInfo('Até mais!');

            return false;
        }

        if ($input === '/clear') {
            $this->conversation->clear();
            $ui->onInfo('Histórico limpo.');

            return true;
        }

        if ($input === '/compact') {
            $this->handleCompact($ui);

            return true;
        }

        if ($input === '/history') {
            $ui->onHistory($this->conversation->messages());

            return true;
        }

        if ($input === '/config' || str_starts_with($input, '/config ')) {
            $this->handleConfig($input, $ui);

            return true;
        }

        if ($input === '/skill' || str_starts_with($input, '/skill ')) {
            $this->handleSkill($input, $ui);

            return true;
        }

        if ($input === '/tools') {
            $this->handleTools($ui);

            return true;
        }

        $this->handleTurn($input, $ui);

        return true;
    }

    public function config(): Config
    {
        return $this->config;
    }

    private function handleConfig(string $input, ChatUiInterface $ui): void
    {
        $rest = trim(substr($input, strlen('/config')));

        if ($rest === '') {
            $promptPreview = mb_strlen($this->config->systemPrompt) > 70
                ? mb_substr($this->config->systemPrompt, 0, 70) . '…'
                : $this->config->systemPrompt;

            $lines = [
                'Configuração atual:',
                "  base_url           = {$this->config->baseUrl}",
                "  model              = {$this->config->model}",
                "  timeout            = {$this->config->timeout}s",
                "  max_retries        = {$this->config->maxRetries}",
                "  context_window     = {$this->config->contextWindow}",
                "  max_output_tokens  = {$this->config->maxOutputTokens} (auto-compact @ {$this->config->compactThreshold()})",
                "  max_iterations     = {$this->config->maxIterations}",
                '  home_dir           = ' . ($this->config->homeDir ?? '.maurice/home (sandbox padrão)'),
                '  workspace          = ' . ($this->config->workspace ?? '(diretório atual)'),
                "  system_prompt      = {$promptPreview}",
                '',
                'Uso: /config set <chave> <valor>  |  /config unset <chave>',
            ];
            $ui->onInfo(implode("\n", $lines));

            return;
        }

        if ($this->configStore === null) {
            $ui->onError('Persistência de configuração (.env) não habilitada nesta sessão.');

            return;
        }

        if (preg_match('/^set\s+(\S+)\s+(.+)$/s', $rest, $matches) === 1) {
            try {
                $saved = $this->configStore->set($matches[1], $matches[2]);
                $this->config = Config::fromEnv();
                $ui->onInfo(
                    "{$saved['envKey']}={$saved['value']} salvo em .env. (Reinicie o Maurice se alterou URL, modelo, timeout, retries ou max_iterations.)",
                );
            } catch (InvalidArgumentException $e) {
                $ui->onError($e->getMessage());
            }

            return;
        }

        if (preg_match('/^unset\s+(\S+)$/', $rest, $matches) === 1) {
            try {
                $envKey = $this->configStore->unset($matches[1]);
                $this->config = Config::fromEnv();
                $ui->onInfo("{$envKey} removido do .env (voltou ao padrão).");
            } catch (InvalidArgumentException $e) {
                $ui->onError($e->getMessage());
            }

            return;
        }

        $ui->onError('Uso inválido. Use: /config  |  /config set <chave> <valor>  |  /config unset <chave>');
    }

    private function handleSkill(string $input, ChatUiInterface $ui): void
    {
        if ($this->skills === null || $this->skills->isEmpty()) {
            $ui->onInfo('Nenhuma skill encontrada em MAURICE_HOME/skills ou .maurice/skills.');

            return;
        }

        $name = trim(substr($input, strlen('/skill')));

        if ($name === '') {
            $lines = ['Skills disponíveis:'];
            foreach ($this->skills->all() as $skill) {
                $scopeLabel = $skill->scope === 'system' ? 'sistema' : 'projeto';
                $lines[] = "  {$skill->name} [{$scopeLabel}] — {$skill->description}";
            }
            $lines[] = '';
            $lines[] = 'Uso: /skill <nome> (injeta a skill diretamente na conversa)';
            $ui->onInfo(implode("\n", $lines));

            return;
        }

        try {
            $body = $this->skills->load($name);
            $this->conversation->addAssistant("[Skill ativa: {$name}]\n\n{$body}");
            $ui->onInfo("Skill '{$name}' carregada na conversa atual.");
        } catch (InvalidArgumentException $e) {
            $ui->onError($e->getMessage());
        }
    }

    private function handleTools(ChatUiInterface $ui): void
    {
        $definitions = $this->tools?->definitions() ?? [];
        if ($definitions === []) {
            $ui->onInfo('Nenhuma ferramenta registrada nesta sessão.');

            return;
        }

        $lines = ['Ferramentas disponíveis:'];
        foreach ($definitions as $def) {
            $fn = $def['function'] ?? [];
            $name = is_string($fn['name'] ?? null) ? $fn['name'] : '?';
            $desc = is_string($fn['description'] ?? null) ? $fn['description'] : '';
            $lines[] = sprintf('  %s — %s', str_pad($name, 22), $desc);
        }

        $ui->onInfo(implode("\n", $lines));
    }

    private function handleCompact(ChatUiInterface $ui): void
    {
        if ($this->compactor === null) {
            $ui->onInfo('Compactação não habilitada.');

            return;
        }

        try {
            $compacted = $this->compactor->compact($this->conversation);
            $ui->onInfo(
                $compacted
                    ? 'Contexto compactado para ' . count($this->conversation->messages()) . ' mensagens.'
                    : 'Histórico curto demais para compactar.',
            );
        } catch (LlmException $e) {
            $ui->onError("Erro ao compactar contexto: {$e->getMessage()}");
        }
    }

    private function handleTurn(string $input, ChatUiInterface $ui): void
    {
        $ui->onAssistantStart();

        try {
            $response = $this->agentLoop->run(
                $input,
                static fn (string $token) => $ui->onToken($token),
                static fn (ToolCall $call, string $result) => $ui->onToolCall($call, $result),
                static fn (int $messageCount) => $ui->onInfo(
                    "Auto-compact durante o loop: contexto reduzido para {$messageCount} mensagens.",
                ),
            );
        } catch (LlmException $e) {
            $ui->onError("Erro ao chamar LLM: {$e->getMessage()}");

            return;
        }

        $ui->onTurnComplete($response);

        if ($this->compactor !== null && $response->usage->promptTokens >= $this->config->compactThreshold()) {
            try {
                if ($this->compactor->compact($this->conversation)) {
                    $ui->onInfo(
                        'Auto-compact: contexto reduzido para ' . count($this->conversation->messages()) . ' mensagens.',
                    );
                }
            } catch (LlmException $e) {
                $ui->onError("Aviso: falha no auto-compact: {$e->getMessage()}");
            }
        }
    }
}
