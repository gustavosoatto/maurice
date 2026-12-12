<?php

declare(strict_types=1);

namespace Maurice\Llm\Dto;

use Maurice\Message\Message;

final readonly class ChatRequest
{
    /**
     * @param list<Message> $messages
     * @param list<array<string, mixed>> $tools
     * @param null|array<string, mixed> $responseFormat
     */
    public function __construct(
        public string $model,
        public array $messages,
        public bool $stream = false,
        public ?float $temperature = null,
        public array $tools = [],
        public ?array $responseFormat = null,
        public ?int $maxTokens = null,
        public ?string $reasoningEffort = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        $payload = [
            'model' => $this->model,
            'messages' => array_map(
                static fn (Message $message): array => $message->toArray(),
                $this->messages,
            ),
            'stream' => $this->stream,
        ];

        if ($this->stream) {
            $payload['stream_options'] = ['include_usage' => true];
        }

        if ($this->temperature !== null) {
            $payload['temperature'] = $this->temperature;
        }

        if ($this->tools !== []) {
            $payload['tools'] = $this->tools;
        }

        if ($this->responseFormat !== null) {
            $payload['response_format'] = $this->responseFormat;
        }

        if ($this->maxTokens !== null) {
            $payload['max_tokens'] = $this->maxTokens;
        }

        if ($this->reasoningEffort !== null) {
            $payload['reasoning_effort'] = $this->reasoningEffort;
        }

        return $payload;
    }
}
