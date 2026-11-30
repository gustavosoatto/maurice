<?php

declare(strict_types=1);

namespace Maurice\Agent;

use DateTimeImmutable;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;
use Maurice\Message\ToolCall;
use Maurice\Observability\TraceLogger;

final class AgentLoop
{
    public function __construct(
        private readonly LlmClientInterface $llm,
        private readonly Conversation $conversation,
        private readonly string $model,
        private readonly int $maxIterations = 5,
        private readonly bool $stream = true,
        private readonly ?TraceLogger $logger = null,
    ) {}

    /**
     * Executa o ciclo agêntico para uma entrada do usuário:
     * estado -> LLM -> tool_calls -> execução -> observação (role: tool) -> condição de parada.
     *
     * @param null|callable(string): void $onToken
     * @param null|callable(ToolCall, string): void $onToolCall
     *
     * @throws LlmException
     */
    public function run(string $userInput, ?callable $onToken = null, ?callable $onToolCall = null): ChatResponse
    {
        $this->conversation->addUser($userInput);
        $this->logger?->log('conversation.user_appended', [
            'content' => $userInput,
            'history_count' => count($this->conversation->messages()),
        ]);

        for ($iteration = 1; $iteration <= $this->maxIterations; $iteration++) {
            $tools = $this->toolDefinitions();

            $this->logger?->log('agent.iteration_start', [
                'iteration' => $iteration,
                'max_iterations' => $this->maxIterations,
                'history_count' => count($this->conversation->messages()),
            ]);

            $request = new ChatRequest(
                model: $this->model,
                messages: $this->conversation->messages(),
                stream: $this->stream,
                tools: $tools,
            );

            try {
                $response = $this->llm->chat($request, $onToken);
            } catch (LlmException $e) {
                $this->conversation->rollbackLast();
                $this->logger?->log('conversation.rollback', [
                    'reason' => $e->getMessage(),
                    'history_count' => count($this->conversation->messages()),
                ]);
                throw $e;
            }

            $this->conversation->addAssistant(
                $response->message->content,
                $response->message->toolCalls,
            );

            if ($this->shouldStop($response)) {
                return $response;
            }

            foreach ($response->message->toolCalls as $toolCall) {
                $result = $this->executeTool($toolCall);
                $this->conversation->addToolResult($toolCall->id, $result);

                $this->logger?->log('tool.executed', [
                    'id' => $toolCall->id,
                    'name' => $toolCall->name,
                    'arguments' => $toolCall->arguments,
                    'result' => $result,
                    'history_count' => count($this->conversation->messages()),
                ]);

                if ($onToolCall !== null) {
                    $onToolCall($toolCall, $result);
                }
            }
        }

        throw new LlmException("Limite máximo de {$this->maxIterations} iterações do loop agêntico atingido.");
    }

    private function shouldStop(ChatResponse $response): bool
    {
        return $response->finishReason !== 'tool_calls' || $response->message->toolCalls === [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function toolDefinitions(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'get_current_datetime',
                    'description' => 'Retorna a data e hora atual do sistema com fuso horário.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => (object) [],
                        'required' => [],
                    ],
                ],
            ],
        ];
    }

    private function executeTool(ToolCall $toolCall): string
    {
        return match ($toolCall->name) {
            'get_current_datetime' => (new DateTimeImmutable())->format(DATE_ATOM),
            default => "Erro: ferramenta desconhecida '{$toolCall->name}'.",
        };
    }
}
