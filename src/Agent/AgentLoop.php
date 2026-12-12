<?php

declare(strict_types=1);

namespace Maurice\Agent;

use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;
use Maurice\Message\ToolCall;
use Maurice\Observability\TraceLogger;
use Maurice\Tools\ToolRegistry;

final class AgentLoop
{
    public function __construct(
        private readonly LlmClientInterface $llm,
        private readonly Conversation $conversation,
        private readonly string $model,
        private readonly int $maxIterations = 5,
        private readonly bool $stream = true,
        private readonly ?TraceLogger $logger = null,
        private readonly ToolRegistry $tools = new ToolRegistry(),
        private readonly ?ContextCompactor $compactor = null,
        private readonly int $compactThreshold = 0,
    ) {}

    /**
     * Executa o ciclo agêntico para uma entrada do usuário:
     * estado -> LLM -> tool_calls -> execução via ToolRegistry -> observação (role: tool) -> parada.
     *
     * @param null|callable(string): void $onToken
     * @param null|callable(ToolCall, string): void $onToolCall
     * @param null|callable(int): void $onCompacted
     *
     * @throws LlmException
     */
    public function run(
        string $userInput,
        ?callable $onToken = null,
        ?callable $onToolCall = null,
        ?callable $onCompacted = null,
    ): ChatResponse {
        $this->conversation->addUser($userInput);
        $this->logger?->log('conversation.user_appended', [
            'content' => $userInput,
            'history_count' => count($this->conversation->messages()),
        ]);

        for ($iteration = 1; $iteration <= $this->maxIterations; $iteration++) {
            $this->logger?->log('agent.iteration_start', [
                'iteration' => $iteration,
                'max_iterations' => $this->maxIterations,
                'history_count' => count($this->conversation->messages()),
            ]);

            $request = new ChatRequest(
                model: $this->model,
                messages: $this->conversation->messages(),
                stream: $this->stream,
                tools: $this->tools->definitions(),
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
                $result = $this->tools->execute($toolCall);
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

            if (
                $this->compactor !== null
                && $this->compactThreshold > 0
                && $response->usage->promptTokens >= $this->compactThreshold
            ) {
                try {
                    if ($this->compactor->compact($this->conversation) && $onCompacted !== null) {
                        $onCompacted(count($this->conversation->messages()));
                    }
                } catch (LlmException $e) {
                    $this->logger?->log('context.compact_error', ['reason' => $e->getMessage()]);
                }
            }
        }

        throw new LlmException("Limite máximo de {$this->maxIterations} iterações do loop agêntico atingido.");
    }

    private function shouldStop(ChatResponse $response): bool
    {
        return $response->finishReason !== 'tool_calls' || $response->message->toolCalls === [];
    }
}
