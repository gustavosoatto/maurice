<?php

declare(strict_types=1);

namespace Maurice\Observability;

use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;
use Maurice\Message\ToolCall;

final class LoggingLlmClient implements LlmClientInterface
{
    public function __construct(
        private readonly LlmClientInterface $inner,
        private readonly TraceLogger $logger,
    ) {}

    public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
    {
        $toolNames = array_map(
            static fn (array $tool): string => (string) ($tool['function']['name'] ?? 'unknown'),
            $request->tools,
        );

        $this->logger->log('llm.request', [
            'model' => $request->model,
            'stream' => $request->stream,
            'history_count' => count($request->messages),
            'tools_injected' => $toolNames,
            'payload' => $request->toPayload(),
        ]);

        try {
            $response = $this->inner->chat($request, $onToken);
        } catch (LlmException $e) {
            $this->logger->log('llm.error', [
                'code' => $e->getCode(),
                'message' => $e->getMessage(),
            ]);

            throw $e;
        }

        $this->logger->log('llm.response', [
            'finish_reason' => $response->finishReason,
            'latency_ms' => round($response->latencyMs, 2),
            'tokens' => [
                'in' => $response->usage->promptTokens,
                'out' => $response->usage->completionTokens,
                'total' => $response->usage->totalTokens,
            ],
            'tool_calls' => array_map(
                static fn (ToolCall $c): array => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'arguments' => $c->arguments,
                ],
                $response->message->toolCalls,
            ),
            'content' => $response->message->content,
        ]);

        return $response;
    }
}
