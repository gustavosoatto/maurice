<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Agent\Conversation;
use Maurice\Message\Role;
use PHPUnit\Framework\TestCase;

final class ConversationTest extends TestCase
{
    public function testStartsWithSystemPrompt(): void
    {
        $conversation = new Conversation('Você é o Maurice.');

        $messages = $conversation->messages();
        self::assertCount(1, $messages);
        self::assertSame(Role::System, $messages[0]->role);
        self::assertSame('Você é o Maurice.', $messages[0]->content);
    }

    public function testAppendsUserAndAssistantMessagesInOrder(): void
    {
        $conversation = new Conversation('System');
        $conversation->addUser('Oi');
        $conversation->addAssistant('Olá!');

        self::assertSame([
            ['role' => 'system', 'content' => 'System'],
            ['role' => 'user', 'content' => 'Oi'],
            ['role' => 'assistant', 'content' => 'Olá!'],
        ], $conversation->toArray());
    }

    public function testClearResetsHistoryKeepingSystemPrompt(): void
    {
        $conversation = new Conversation('System');
        $conversation->addUser('Pergunta');
        $conversation->addAssistant('Resposta');

        $conversation->clear();

        self::assertCount(1, $conversation->messages());
        self::assertSame(Role::System, $conversation->messages()[0]->role);
    }

    public function testRollbackLastRemovesOnlyLastNonSystemMessage(): void
    {
        $conversation = new Conversation('System');
        $conversation->addUser('Pergunta que falhou');

        $conversation->rollbackLast();
        self::assertCount(1, $conversation->messages());

        // Chamar rollbackLast de novo nunca apaga o system prompt
        $conversation->rollbackLast();
        self::assertCount(1, $conversation->messages());
        self::assertSame(Role::System, $conversation->messages()[0]->role);
    }
}
