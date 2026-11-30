<?php

declare(strict_types=1);

namespace Maurice\Message;

final readonly class Message
{
    /**
     * @param list<ToolCall> $toolCalls
     */
    public function __construct(
        public Role $role,
        public string $content,
        public array $toolCalls = [],
        public ?string $toolCallId = null,
    ) {}

    public static function system(string $content): self
    {
        return new self(Role::System, $content);
    }

    public static function user(string $content): self
    {
        return new self(Role::User, $content);
    }

    /**
     * @param list<ToolCall> $toolCalls
     */
    public static function assistant(string $content, array $toolCalls = []): self
    {
        return new self(Role::Assistant, $content, toolCalls: $toolCalls);
    }

    public static function tool(string $toolCallId, string $content): self
    {
        return new self(Role::Tool, $content, toolCallId: $toolCallId);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'role' => $this->role->value,
            'content' => $this->content,
        ];

        if ($this->toolCalls !== []) {
            $data['tool_calls'] = array_map(
                static fn (ToolCall $call): array => $call->toOpenAiArray(),
                $this->toolCalls,
            );
        }

        if ($this->toolCallId !== null) {
            $data['tool_call_id'] = $this->toolCallId;
        }

        return $data;
    }
}
