<?php

declare(strict_types=1);

namespace Maurice\Llm\Dto;

use Maurice\Message\Message;

final readonly class ChatResponse
{
    public function __construct(
        public Message $message,
        public TokenUsage $usage,
        public string $finishReason,
        public float $latencyMs,
    ) {}
}
