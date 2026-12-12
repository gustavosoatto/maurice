<?php

declare(strict_types=1);

namespace Maurice\Ui;

use Maurice\Llm\Dto\ChatResponse;
use Maurice\Message\Message;
use Maurice\Message\ToolCall;

interface ChatUiInterface
{
    public function onAssistantStart(): void;

    public function onToken(string $token): void;

    public function onToolCall(ToolCall $call, string $result): void;

    public function onTurnComplete(ChatResponse $response): void;

    /**
     * @param list<Message> $messages
     */
    public function onHistory(array $messages): void;

    public function onInfo(string $message): void;

    public function onError(string $message): void;
}
