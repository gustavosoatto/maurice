<?php

declare(strict_types=1);

namespace Maurice\Agent;

use Maurice\Message\Message;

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

    public function addAssistant(string $content): void
    {
        $this->messages[] = Message::assistant($content);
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
     * @return list<Message>
     */
    public function messages(): array
    {
        return $this->messages;
    }

    /**
     * @return list<array{role: string, content: string}>
     */
    public function toArray(): array
    {
        return array_map(
            static fn (Message $message): array => $message->toArray(),
            $this->messages,
        );
    }
}
