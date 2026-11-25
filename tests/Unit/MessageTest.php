<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Message\Message;
use Maurice\Message\Role;
use PHPUnit\Framework\TestCase;

final class MessageTest extends TestCase
{
    public function testFactoriesCreateMessagesWithExpectedRoles(): void
    {
        $system = Message::system('Seja conciso.');
        $user = Message::user('Olá');
        $assistant = Message::assistant('Oi!');

        self::assertSame(Role::System, $system->role);
        self::assertSame('Seja conciso.', $system->content);

        self::assertSame(Role::User, $user->role);
        self::assertSame('Olá', $user->content);

        self::assertSame(Role::Assistant, $assistant->role);
        self::assertSame('Oi!', $assistant->content);
    }

    public function testToArraySerializesToOpenAiFormat(): void
    {
        $message = Message::user('Qual o meu nome?');

        self::assertSame(
            ['role' => 'user', 'content' => 'Qual o meu nome?'],
            $message->toArray(),
        );
    }
}
