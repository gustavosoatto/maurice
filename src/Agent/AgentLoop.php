<?php

declare(strict_types=1);

namespace Maurice\Agent;

use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;

final class AgentLoop
{
    public function __construct(
        private readonly LlmClientInterface $llm,
        private readonly Conversation $conversation,
        private readonly string $model,
        private readonly int $maxIterations = 5,
        private readonly bool $stream = true,
    ) {}

    /**
     * Executa o ciclo agêntico para uma entrada do usuário:
     * estado -> LLM -> observação -> condição de parada (com guarda maxIterations).
     *
     * @param null|callable(string): void $onToken
     *
     * @throws LlmException
     */
    public function run(string $userInput, ?callable $onToken = null): ChatResponse
    {
        $this->conversation->addUser($userInput);

        for ($iteration = 1; $iteration <= $this->maxIterations; $iteration++) {
            $request = new ChatRequest(
                model: $this->model,
                messages: $this->conversation->messages(),
                stream: $this->stream,
            );

            try {
                $response = $this->llm->chat($request, $onToken);
            } catch (LlmException $e) {
                $this->conversation->rollbackLast();
                throw $e;
            }

            $this->conversation->addAssistant($response->message->content);

            if ($this->shouldStop($response)) {
                return $response;
            }
        }

        throw new LlmException("Limite máximo de {$this->maxIterations} iterações do loop agêntico atingido.");
    }

    private function shouldStop(ChatResponse $response): bool
    {
        return $response->finishReason !== 'tool_calls';
    }
}
