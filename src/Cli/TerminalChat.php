<?php

declare(strict_types=1);

namespace Maurice\Cli;

use Maurice\Agent\ChatSession;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Message\Message;
use Maurice\Message\Role;
use Maurice\Message\ToolCall;
use Maurice\Ui\ChatUiInterface;

final class TerminalChat implements ChatUiInterface
{
    /** @var resource */
    private $input;
    /** @var resource */
    private $output;
    /** @var resource */
    private $error;

    private readonly Ansi $ansi;
    private readonly Spinner $spinner;
    private readonly bool $useReadline;
    private bool $hasStreamedInIteration = false;
    private string $lastHistoryEntry = '';

    private const array SLASH_COMMANDS = [
        '/history',
        '/compact',
        '/clear',
        '/config',
        '/skills',
        '/tools',
        '/verbose',
        '/help',
        '/exit',
    ];

    /**
     * @param null|resource $input
     * @param null|resource $output
     * @param null|resource $error
     */
    public function __construct(
        private readonly ChatSession $session,
        $input = null,
        $output = null,
        $error = null,
        private bool $verbose = false,
        ?bool $useColor = null,
        private readonly string $workspace = '',
    ) {
        $this->input = $input ?? STDIN;
        $this->output = $output ?? STDOUT;
        $this->error = $error ?? STDERR;
        $this->ansi = $useColor === null ? Ansi::forStream($this->output) : new Ansi($useColor);
        $isOutputTty = function_exists('stream_isatty') && @stream_isatty($this->output);
        $isInputTty = $input === null && function_exists('stream_isatty') && @stream_isatty($this->input);
        $this->spinner = new Spinner($this->output, $this->ansi, animated: $isOutputTty && $this->ansi->enabled);
        $this->useReadline = $isInputTty && $isOutputTty && function_exists('readline');
    }

    public function start(): void
    {
        $this->renderBanner();
        $this->configureReadline();

        while (true) {
            $line = $this->readLine();

            if ($line === false) {
                fwrite($this->output, "\n");
                $this->onInfo('Até mais!');
                break;
            }

            $trimmed = trim($line);

            if ($this->useReadline && $trimmed !== '' && $trimmed !== $this->lastHistoryEntry) {
                readline_add_history($trimmed);
                $this->lastHistoryEntry = $trimmed;
            }

            if ($trimmed === '/verbose') {
                $this->verbose = !$this->verbose;
                $this->onInfo(
                    $this->verbose
                        ? 'Modo verbose ativado (saída das ferramentas será expandida).'
                        : 'Modo verbose desativado (saída das ferramentas compacta).',
                );
                continue;
            }

            if ($trimmed === '/help') {
                $this->renderHelp();
                continue;
            }

            if (!$this->session->handleInput($line, $this)) {
                break;
            }
        }
    }

    public function onAssistantStart(): void
    {
        $this->hasStreamedInIteration = false;
        fwrite($this->output, "\n");
        $this->spinner->start('Pensando...');
    }

    public function onToken(string $token): void
    {
        if (!$this->hasStreamedInIteration) {
            $this->spinner->stop();
            fwrite($this->output, $this->ansi->boldMagenta('◆ Maurice') . "\n");
            $this->hasStreamedInIteration = true;
        }

        fwrite($this->output, $token);
    }

    public function onToolCall(ToolCall $call, string $result): void
    {
        $this->spinner->stop();

        if ($this->hasStreamedInIteration) {
            fwrite($this->output, "\n");
            $this->hasStreamedInIteration = false;
        }

        $isError = str_starts_with($result, 'Erro');
        $icon = $isError ? $this->ansi->boldRed('✗') : $this->ansi->boldGreen('✓');
        $args = $this->formatArguments($call->arguments);

        fwrite(
            $this->output,
            sprintf(
                "  %s %s%s\n",
                $icon,
                $this->ansi->bold($call->name),
                $this->ansi->dim("({$args})"),
            ),
        );

        if ($this->verbose) {
            $preview = mb_strlen($result) > 400 ? mb_substr($result, 0, 400) . '…' : $result;
            foreach (explode("\n", $preview) as $line) {
                fwrite($this->output, $this->ansi->gray("    │ {$line}") . "\n");
            }
        }

        $this->spinner->start('Processando resultado...');
    }

    public function onTurnComplete(ChatResponse $response): void
    {
        $this->spinner->stop();
        $config = $this->session->config();
        $inputBudget = max(256, $config->contextWindow - $config->maxOutputTokens);
        $promptTokens = $response->usage->promptTokens;
        $ratio = $inputBudget > 0 ? min(1.0, $promptTokens / $inputBudget) : 0.0;
        $percent = (int) round($ratio * 100);

        $bar = $this->renderContextBar($ratio, $percent);
        $latency = $response->latencyMs >= 1000
            ? sprintf('%.2fs', $response->latencyMs / 1000)
            : sprintf('%.0fms', $response->latencyMs);

        $meta = sprintf(
            '%s · %d in / %d out · ctx %s (%d/%d)',
            $latency,
            $promptTokens,
            $response->usage->completionTokens,
            $bar,
            $promptTokens,
            $inputBudget,
        );

        if ($response->finishReason !== 'stop') {
            $meta .= " · finish={$response->finishReason}";
        }

        fwrite($this->output, "\n" . $this->ansi->dim("  {$meta}") . "\n\n");
    }

    /**
     * @param list<Message> $messages
     */
    public function onHistory(array $messages): void
    {
        fwrite($this->output, "\n" . $this->ansi->bold('Histórico da conversa') . "\n");

        foreach ($messages as $index => $message) {
            $badge = $this->formatRoleBadge($message);
            $body = $message->content;

            if ($message->toolCalls !== []) {
                $names = array_map(static fn (ToolCall $c): string => $c->name . '()', $message->toolCalls);
                $body = trim($body . ' [tool_calls: ' . implode(', ', $names) . ']');
            }

            $body = preg_replace('/\s+/', ' ', $body) ?? $body;
            if (mb_strlen($body) > 160) {
                $body = mb_substr($body, 0, 160) . '…';
            }

            fwrite(
                $this->output,
                sprintf("  %s %s %s\n", $this->ansi->dim(sprintf('[%02d]', $index)), $badge, $body),
            );
        }

        fwrite($this->output, "\n");
    }

    public function onInfo(string $message): void
    {
        $lines = explode("\n", $message);
        $first = array_shift($lines);
        fwrite($this->output, $this->ansi->cyan('  ℹ ') . $this->ansi->dim($first) . "\n");

        foreach ($lines as $line) {
            fwrite($this->output, '    ' . $this->ansi->dim($line) . "\n");
        }

        fwrite($this->output, "\n");
    }

    public function onError(string $message): void
    {
        $this->spinner->stop();
        fwrite($this->error, "\n" . $this->ansi->boldRed("  ✖ {$message}") . "\n\n");
    }

    private function readLine(): string|false
    {
        if ($this->useReadline) {
            $prompt = $this->ansi->enabled
                ? "\001\033[1;36m\002❯ \001\033[0m\002"
                : '❯ ';

            return readline($prompt);
        }

        fwrite($this->output, $this->ansi->boldCyan('❯ '));

        return fgets($this->input);
    }

    private function configureReadline(): void
    {
        if (!$this->useReadline || !function_exists('readline_completion_function')) {
            return;
        }

        readline_completion_function(static function (string $input): array {
            $matches = array_values(array_filter(
                self::SLASH_COMMANDS,
                static fn (string $cmd): bool => $input === '' || str_starts_with($cmd, $input),
            ));

            return $matches === [] ? self::SLASH_COMMANDS : $matches;
        });
    }

    private function renderBanner(): void
    {
        $config = $this->session->config();
        $workspace = $this->shortenPath($this->workspace !== '' ? $this->workspace : (getcwd() ?: ''));
        $verboseLabel = $this->verbose ? 'on' : 'off';

        $border = $this->ansi->gray('──────────────────────────────────────────────────────────────────────────────');
        $pipe = $this->ansi->gray('│');

        fwrite($this->output, "\n");
        fwrite(
            $this->output,
            $this->ansi->gray('╭─ ') . $this->ansi->boldMagenta('Maurice') . ' ' . $this->ansi->gray('────────────────────────────────────────────────────────────────────') . "\n",
        );
        fwrite(
            $this->output,
            sprintf(
                "%s %s  %s %s\n",
                $pipe,
                $this->ansi->dim('modelo   '),
                $this->ansi->bold($config->model),
                $this->ansi->dim("· {$config->baseUrl}"),
            ),
        );

        if ($workspace !== '') {
            fwrite(
                $this->output,
                sprintf("%s %s  %s\n", $pipe, $this->ansi->dim('workspace'), $this->ansi->cyan($workspace)),
            );
        }

        fwrite(
            $this->output,
            sprintf(
                "%s %s  %s\n",
                $pipe,
                $this->ansi->dim('contexto '),
                $this->ansi->dim(sprintf(
                    '%d tokens · auto-compact @ %d · verbose %s',
                    $config->contextWindow,
                    $config->compactThreshold(),
                    $verboseLabel,
                )),
            ),
        );
        fwrite(
            $this->output,
            sprintf(
                "%s %s  %s\n",
                $pipe,
                $this->ansi->dim('comandos '),
                $this->ansi->dim('/history  /compact  /clear  /config  /skills  /tools  /verbose  /help  /exit'),
            ),
        );
        fwrite($this->output, $this->ansi->gray('╰') . $border . "\n\n");
    }

    private function renderHelp(): void
    {
        $commands = [
            '/history' => 'Exibe o histórico atual da conversa',
            '/compact' => 'Compacta o contexto antigo via resumo estruturado',
            '/clear' => 'Limpa o histórico mantendo o system prompt',
            '/config' => 'Exibe ou altera variáveis do .env (/config set <chave> <valor>)',
            '/skills' => 'Lista ou carrega uma skill sob demanda (/skills <nome>)',
            '/tools' => 'Lista todas as ferramentas executáveis registradas',
            '/verbose' => 'Alterna exibição expandida da saída das ferramentas',
            '/help' => 'Mostra esta lista de comandos',
            '/exit' => 'Encerra o Maurice',
        ];

        fwrite($this->output, "\n" . $this->ansi->bold('Comandos disponíveis') . "\n");
        foreach ($commands as $cmd => $desc) {
            fwrite(
                $this->output,
                sprintf("  %s  %s\n", $this->ansi->cyan(str_pad($cmd, 10)), $this->ansi->dim($desc)),
            );
        }
        fwrite($this->output, "\n");
    }

    private function renderContextBar(float $ratio, int $percent): string
    {
        $width = 10;
        $filled = (int) round($ratio * $width);
        $bar = str_repeat('█', $filled) . str_repeat('░', max(0, $width - $filled));
        $label = "[{$bar}] {$percent}%";

        if ($percent >= 85) {
            return $this->ansi->red($label);
        }

        if ($percent >= 60) {
            return $this->ansi->yellow($label);
        }

        return $this->ansi->green($label);
    }

    private function formatRoleBadge(Message $message): string
    {
        $label = $message->toolCallId !== null
            ? "{$message->role->value}:{$message->toolCallId}"
            : $message->role->value;

        return match ($message->role) {
            Role::System => $this->ansi->gray("({$label})"),
            Role::User => $this->ansi->cyan("({$label})"),
            Role::Assistant => $this->ansi->magenta("({$label})"),
            Role::Tool => $this->ansi->green("({$label})"),
        };
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function formatArguments(array $arguments): string
    {
        if ($arguments === []) {
            return '';
        }

        $parts = [];
        foreach ($arguments as $key => $value) {
            $encoded = is_string($value)
                ? '"' . (mb_strlen($value) > 40 ? mb_substr($value, 0, 40) . '…' : $value) . '"'
                : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $parts[] = "{$key}={$encoded}";
        }

        return implode(', ', $parts);
    }

    private function shortenPath(string $path): string
    {
        $home = getenv('HOME');

        if (is_string($home) && $home !== '' && str_starts_with($path, $home)) {
            return '~' . substr($path, strlen($home));
        }

        return $path;
    }
}
