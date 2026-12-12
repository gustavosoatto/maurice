<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Agent\AgentLoop;
use Maurice\Agent\ContextCompactor;
use Maurice\Agent\Conversation;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\Dto\TokenUsage;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;
use Maurice\Message\Message;
use Maurice\Message\Role;
use Maurice\Message\ToolCall;
use Maurice\Tools\GetCurrentDatetimeTool;
use Maurice\Tools\ToolRegistry;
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
        $loop = new AgentLoop(
            $fakeLlm,
            $conversation,
            model: 'qwen2.5:7b',
            tools: new ToolRegistry(new GetCurrentDatetimeTool()),
        );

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

    public function testExecutesToolCallAndCompletesOnSecondIteration(): void
    {
        $fakeLlm = new class implements LlmClientInterface {
            public int $calls = 0;

            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                $this->calls++;

                if ($this->calls === 1) {
                    return new ChatResponse(
                        message: Message::assistant('', [
                            new ToolCall('call_dt_1', 'get_current_datetime', []),
                        ]),
                        usage: new TokenUsage(120, 15, 135),
                        finishReason: 'tool_calls',
                        latencyMs: 10.0,
                    );
                }

                $lastMessage = $request->messages[array_key_last($request->messages)];
                $answer = "Agora são {$lastMessage->content}.";

                if ($onToken !== null) {
                    $onToken($answer);
                }

                return new ChatResponse(
                    message: Message::assistant($answer),
                    usage: new TokenUsage(160, 12, 172),
                    finishReason: 'stop',
                    latencyMs: 8.0,
                );
            }
        };

        $conversation = new Conversation('Você é o Maurice.');
        $loop = new AgentLoop(
            $fakeLlm,
            $conversation,
            model: 'qwen2.5:7b',
            tools: new ToolRegistry(new GetCurrentDatetimeTool()),
        );

        $toolEvents = [];
        $response = $loop->run(
            'Que horas são?',
            null,
            static function (ToolCall $call, string $result) use (&$toolEvents): void {
                $toolEvents[] = [$call->name, $result];
            },
        );

        self::assertSame(2, $fakeLlm->calls);
        self::assertCount(1, $toolEvents);
        self::assertSame('get_current_datetime', $toolEvents[0][0]);
        self::assertStringContainsString('Agora são ', $response->message->content);

        // system -> user -> assistant(tool_calls) -> tool(observation) -> assistant(final)
        $messages = $conversation->messages();
        self::assertCount(5, $messages);
        self::assertSame(Role::Assistant, $messages[2]->role);
        self::assertCount(1, $messages[2]->toolCalls);
        self::assertSame(Role::Tool, $messages[3]->role);
        self::assertSame('call_dt_1', $messages[3]->toolCallId);
        self::assertSame(Role::Assistant, $messages[4]->role);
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
                    message: Message::assistant('', [
                        new ToolCall("call_{$this->calls}", 'get_current_datetime', []),
                    ]),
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

    public function testCompactsContextBetweenIterationsWhenThresholdIsReached(): void
    {
        $fakeLlm = new class implements LlmClientInterface {
            public int $calls = 0;

            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                $this->calls++;

                if ($this->calls === 1) {
                    // Iteração 1: dispara tool call já acima do compactThreshold (200)
                    return new ChatResponse(
                        message: Message::assistant('', [new ToolCall('c1', 'get_current_datetime', [])]),
                        usage: new TokenUsage(250, 15, 265),
                        finishReason: 'tool_calls',
                        latencyMs: 5.0,
                    );
                }

                if ($this->calls === 2) {
                    // Chamada do ContextCompactor entre iterações
                    return new ChatResponse(
                        message: Message::assistant(json_encode([
                            'summary' => 'Usuário pediu a hora após conversa anterior.',
                            'key_facts' => ['Pedido de hora'],
                        ], JSON_THROW_ON_ERROR)),
                        usage: new TokenUsage(80, 25, 105),
                        finishReason: 'stop',
                        latencyMs: 6.0,
                    );
                }

                // Iteração 2: resposta final após compactação
                return new ChatResponse(
                    message: Message::assistant('Hora verificada!'),
                    usage: new TokenUsage(120, 10, 130),
                    finishReason: 'stop',
                    latencyMs: 4.0,
                );
            }
        };

        $conversation = new Conversation('System');
        $conversation->addUser('Pergunta antiga 1');
        $conversation->addAssistant('Resposta antiga 1');
        $conversation->addUser('Pergunta antiga 2');
        $conversation->addAssistant('Resposta antiga 2');

        $compactor = new ContextCompactor($fakeLlm, 'qwen3.5:9b', keepRecentMessages: 2);
        $loop = new AgentLoop(
            $fakeLlm,
            $conversation,
            model: 'qwen3.5:9b',
            tools: new ToolRegistry(new GetCurrentDatetimeTool()),
            compactor: $compactor,
            compactThreshold: 200,
        );

        $compactedCounts = [];
        $response = $loop->run(
            'Que horas são?',
            onCompacted: static function (int $count) use (&$compactedCounts): void {
                $compactedCounts[] = $count;
            },
        );

        self::assertSame(3, $fakeLlm->calls);
        self::assertSame('Hora verificada!', $response->message->content);
        self::assertCount(1, $compactedCounts);
    }
}
