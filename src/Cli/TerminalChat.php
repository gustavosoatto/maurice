<?php

declare(strict_types=1);

namespace Maurice\Cli;

use Maurice\Agent\AgentLoop;
use Maurice\Agent\Conversation;
use Maurice\Config;
use Maurice\Llm\LlmException;
use Maurice\Message\ToolCall;

final class TerminalChat
{
    /** @var resource */
    private $input;
    /** @var resource */
    private $output;
    /** @var resource */
    private $error;

    /**
     * @param null|resource $input
     * @param null|resource $output
     * @param null|resource $error
     */
    public function __construct(
        private readonly Config $config,
        private readonly Conversation $conversation,
        private readonly AgentLoop $agentLoop,
        $input = null,
        $output = null,
        $error = null,
    ) {
        $this->input = $input ?? STDIN;
        $this->output = $output ?? STDOUT;
        $this->error = $error ?? STDERR;
    }

    public function start(): void
    {
        fwrite(
            $this->output,
            "Maurice iniciado ({$this->config->model} @ {$this->config->baseUrl}). Comandos: /history, /clear, /exit\n\n",
        );

        while (true) {
            fwrite($this->output, 'Você > ');
            $line = fgets($this->input);

            if ($line === false) {
                fwrite($this->output, "\nAté mais!\n");
                break;
            }

            $input = trim($line);

            if ($input === '') {
                continue;
            }

            if ($input === '/exit') {
                fwrite($this->output, "Até mais!\n");
                break;
            }

            if ($input === '/clear') {
                $this->conversation->clear();
                fwrite($this->output, "[histórico limpo]\n\n");
                continue;
            }

            if ($input === '/history') {
                foreach ($this->conversation->messages() as $index => $message) {
                    $label = $message->toolCallId !== null
                        ? "{$message->role->value}:{$message->toolCallId}"
                        : $message->role->value;

                    $body = $message->content;
                    if ($message->toolCalls !== []) {
                        $names = array_map(static fn (ToolCall $c): string => $c->name . '()', $message->toolCalls);
                        $body = trim($body . ' [tool_calls: ' . implode(', ', $names) . ']');
                    }

                    fwrite($this->output, sprintf("[%d] (%s): %s\n", $index, $label, $body));
                }
                fwrite($this->output, "\n");
                continue;
            }

            fwrite($this->output, "\nMaurice > ");

            try {
                $response = $this->agentLoop->run(
                    $input,
                    fn (string $token): int|false => fwrite($this->output, $token),
                    fn (ToolCall $call, string $result): int|false => fwrite(
                        $this->output,
                        sprintf(
                            "\n[tool] %s(%s) => %s\nMaurice > ",
                            $call->name,
                            json_encode($call->arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                            mb_strlen($result) > 120 ? mb_substr($result, 0, 120) . '...' : $result,
                        ),
                    ),
                );
            } catch (LlmException $e) {
                fwrite($this->error, "\n[erro ao chamar LLM: {$e->getMessage()}]\n\n");
                continue;
            }

            fwrite($this->output, sprintf(
                "\n[finish_reason: %s | %.0f ms | tokens: %d in / %d out / %d total]\n\n",
                $response->finishReason,
                $response->latencyMs,
                $response->usage->promptTokens,
                $response->usage->completionTokens,
                $response->usage->totalTokens,
            ));
        }
    }
}
