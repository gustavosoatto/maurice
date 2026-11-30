<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Message\Message;
use Maurice\Message\Role;
use Maurice\Message\ToolCall;
use PHPUnit\Framework\TestCase;

final class MessageTest extends TestCase
{
    public function testFactoriesCreateMessagesWithExpectedRoles(): void
    {
        $system = Message::system('Seja conciso.');
        $user = Message::user('Olá');
        $assistant = Message::assistant('Oi!');
        $tool = Message::tool('call_1', '2026-11-30T14:30:00-03:00');

        self::assertSame(Role::System, $system->role);
        self::assertSame('Seja conciso.', $system->content);

        self::assertSame(Role::User, $user->role);
        self::assertSame('Olá', $user->content);

        self::assertSame(Role::Assistant, $assistant->role);
        self::assertSame('Oi!', $assistant->content);

        self::assertSame(Role::Tool, $tool->role);
        self::assertSame('call_1', $tool->toolCallId);
        self::assertSame('2026-11-30T14:30:00-03:00', $tool->content);
    }

    public function testToArraySerializesToOpenAiFormat(): void
    {
        $message = Message::user('Qual o meu nome?');

        self::assertSame(
            ['role' => 'user', 'content' => 'Qual o meu nome?'],
            $message->toArray(),
        );
    }

    public function testToArraySerializesAssistantToolCallsAndToolResponse(): void
    {
        $assistant = Message::assistant('', [
            new ToolCall('call_abc', 'get_current_datetime', []),
        ]);

        self::assertSame([
            'role' => 'assistant',
            'content' => '',
            'tool_calls' => [
                [
                    'id' => 'call_abc',
                    'type' => 'function',
                    'function' => [
                        'name' => 'get_current_datetime',
                        'arguments' => '{}',
                    ],
                ],
            ],
        ], $assistant->toArray());

        $tool = Message::tool('call_abc', '2026-11-30T14:30:00-03:00');

        self::assertSame([
            'role' => 'tool',
            'content' => '2026-11-30T14:30:00-03:00',
            'tool_call_id' => 'call_abc',
        ], $tool->toArray());
    }
}
