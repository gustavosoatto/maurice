<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Agent\AgentLoop;
use Maurice\Agent\Conversation;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\Dto\TokenUsage;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;
use Maurice\Message\Message;
use Maurice\Message\Role;
use PHPUnit\Framework\TestCase;

final class AgentLoopTest extends TestCase
{
    public function testRunsSingleTurnUpdatesConversationAndStreamsTokens(): void
    {
        $fakeLlm = new class implements LlmClientInterface {
            public ?ChatRequest $lastRequest = null;

            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                $this->lastRequest = $request;

                if ($onToken !== null) {
                    $onToken('Olá, ');
                    $onToken('Gustavo!');
                }

                return new ChatResponse(
                    message: Message::assistant('Olá, Gustavo!'),
                    usage: new TokenUsage(10, 5, 15),
                    finishReason: 'stop',
                    latencyMs: 12.5,
                );
            }
        };

        $conversation = new Conversation('Você é o Maurice.');
        $loop = new AgentLoop($fakeLlm, $conversation, model: 'qwen2.5:7b');

        $streamed = [];
        $response = $loop->run('Oi', static function (string $token) use (&$streamed): void {
            $streamed[] = $token;
        });

        self::assertSame(['Olá, ', 'Gustavo!'], $streamed);
        self::assertSame('Olá, Gustavo!', $response->message->content);
        self::assertNotNull($fakeLlm->lastRequest);
        self::assertTrue($fakeLlm->lastRequest->stream);

        $messages = $conversation->messages();
        self::assertCount(3, $messages);
        self::assertSame(Role::User, $messages[1]->role);
        self::assertSame('Oi', $messages[1]->content);
        self::assertSame(Role::Assistant, $messages[2]->role);
        self::assertSame('Olá, Gustavo!', $messages[2]->content);
    }

    public function testRollsBackUserMessageWhenLlmFails(): void
    {
        $failingLlm = new class implements LlmClientInterface {
            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                throw new LlmException('Conexão recusada');
            }
        };

        $conversation = new Conversation('System');
        $loop = new AgentLoop($failingLlm, $conversation, model: 'qwen2.5:7b');

        try {
            $loop->run('Oi');
            self::fail('Era esperado lançar LlmException.');
        } catch (LlmException $e) {
            self::assertSame('Conexão recusada', $e->getMessage());
            self::assertCount(1, $conversation->messages());
            self::assertSame(Role::System, $conversation->messages()[0]->role);
        }
    }

    public function testThrowsWhenMaxIterationsIsExceeded(): void
    {
        $neverStopsLlm = new class implements LlmClientInterface {
            public int $calls = 0;

            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                $this->calls++;

                return new ChatResponse(
                    message: Message::assistant(''),
                    usage: new TokenUsage(),
                    finishReason: 'tool_calls',
                    latencyMs: 1.0,
                );
            }
        };

        $conversation = new Conversation('System');
        $loop = new AgentLoop($neverStopsLlm, $conversation, model: 'qwen2.5:7b', maxIterations: 3);

        try {
            $loop->run('Execute algo em loop');
            self::fail('Era esperado lançar LlmException ao atingir maxIterations.');
        } catch (LlmException $e) {
            self::assertSame(3, $neverStopsLlm->calls);
            self::assertStringContainsString('3 iterações', $e->getMessage());
        }
    }
}
