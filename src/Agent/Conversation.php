<?php

declare(strict_types=1);

namespace Maurice\Agent;

use Maurice\Message\Message;
use Maurice\Message\ToolCall;

final class Conversation
{
    /** @var list<Message> */
    private array $messages = [];

    public function __construct(
        private readonly string $systemPrompt,
    ) {
        $this->clear();
    }

    public function addUser(string $content): void
    {
        $this->messages[] = Message::user($content);
    }

    /**
     * @param list<ToolCall> $toolCalls
     */
    public function addAssistant(string $content, array $toolCalls = []): void
    {
        $this->messages[] = Message::assistant($content, $toolCalls);
    }

    public function addToolResult(string $toolCallId, string $content): void
    {
        $this->messages[] = Message::tool($toolCallId, $content);
    }

    public function rollbackLast(): void
    {
        if (count($this->messages) > 1) {
            array_pop($this->messages);
        }
    }

    public function clear(): void
    {
        $this->messages = [
            Message::system($this->systemPrompt),
        ];
    }

    /**
     * Substitui o histórico mantendo sempre o system prompt original no índice 0.
     *
     * @param list<Message> $messages
     */
    public function replaceNonSystemMessages(array $messages): void
    {
        $this->messages = [
            Message::system($this->systemPrompt),
            ...$messages,
        ];
    }

    /**
     * @return list<Message>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function toArray(): array
    {
        return array_map(
            static fn (Message $message): array => $message->toArray(),
            $this->messages,
        );
    }
}
