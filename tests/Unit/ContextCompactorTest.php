<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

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
use PHPUnit\Framework\TestCase;

final class ContextCompactorTest extends TestCase
{
    public function testSkipsCompactionWhenHistoryIsShort(): void
    {
        $fakeLlm = new class implements LlmClientInterface {
            public int $calls = 0;

            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                $this->calls++;
                throw new LlmException('Não deveria chamar a LLM.');
            }
        };

        $conversation = new Conversation('System');
        $conversation->addUser('Oi');
        $conversation->addAssistant('Olá!');

        $compactor = new ContextCompactor($fakeLlm, 'qwen2.5:7b', keepRecentMessages: 4);

        self::assertFalse($compactor->compact($conversation));
        self::assertSame(0, $fakeLlm->calls);
        self::assertCount(3, $conversation->messages());
    }

    public function testCompactsOlderMessagesUsingStructuredOutputAndKeepsRecent(): void
    {
        $fakeLlm = new class implements LlmClientInterface {
            public ?ChatRequest $lastRequest = null;

            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                $this->lastRequest = $request;

                $json = json_encode([
                    'summary' => 'Gustavo apresentou seu nome e discutiu o projeto Maurice.',
                    'key_facts' => ['Usuário se chama Gustavo', 'Stack PHP 8.5 + Ollama'],
                ], JSON_THROW_ON_ERROR);

                return new ChatResponse(
                    message: Message::assistant($json),
                    usage: new TokenUsage(100, 30, 130),
                    finishReason: 'stop',
                    latencyMs: 25.0,
                );
            }
        };

        $conversation = new Conversation('Você é o Maurice.');
        $conversation->addUser('Oi, sou Gustavo');
        $conversation->addAssistant('Prazer, Gustavo!');
        $conversation->addUser('Estamos criando o Maurice em PHP 8.5');
        $conversation->addAssistant('Ótimo, com Ollama!');
        $conversation->addUser('Qual é o próximo passo?');
        $conversation->addAssistant('Compactação de contexto.');

        // 1 system + 6 mensagens = 7 total; mantém 2 recentes, resume 4 antigas
        $compactor = new ContextCompactor($fakeLlm, 'qwen2.5:7b', keepRecentMessages: 2);

        self::assertTrue($compactor->compact($conversation));
        self::assertNotNull($fakeLlm->lastRequest);
        self::assertFalse($fakeLlm->lastRequest->stream);
        self::assertSame('none', $fakeLlm->lastRequest->reasoningEffort);
        self::assertSame('none', $fakeLlm->lastRequest->toPayload()['reasoning_effort']);
        self::assertNotNull($fakeLlm->lastRequest->responseFormat);
        self::assertSame('json_schema', $fakeLlm->lastRequest->responseFormat['type']);

        // Agora deve ter: system + resumo + 2 recentes = 4 mensagens
        $messages = $conversation->messages();
        self::assertCount(4, $messages);
        self::assertSame(Role::System, $messages[0]->role);
        self::assertStringContainsString('[Resumo do contexto anterior]', $messages[1]->content);
        self::assertStringContainsString('Usuário se chama Gustavo', $messages[1]->content);
        self::assertSame('Qual é o próximo passo?', $messages[2]->content);
        self::assertSame('Compactação de contexto.', $messages[3]->content);
    }

    public function testNeverLeavesOrphanToolMessageAtStartOfRecentBlock(): void
    {
        $fakeLlm = new class implements LlmClientInterface {
            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                return new ChatResponse(
                    message: Message::assistant(json_encode([
                        'summary' => 'Resumo anterior.',
                        'key_facts' => [],
                    ], JSON_THROW_ON_ERROR)),
                    usage: new TokenUsage(50, 20, 70),
                    finishReason: 'stop',
                    latencyMs: 5.0,
                );
            }
        };

        $conversation = new Conversation('System');
        $conversation->addUser('Turno 1');
        $conversation->addAssistant('Resposta 1');
        $conversation->addUser('Leia arquivo');
        $conversation->addAssistant('', [new ToolCall('c1', 'read_file', ['path' => 'README.md'])]);
        $conversation->addToolResult('c1', 'conteúdo do README');

        // keepRecentMessages = 1 cairia exatamente em Role::Tool ('c1')!
        // O compactor deve recuar o corte para incluir o assistant(tool_calls) junto com o tool result.
        $compactor = new ContextCompactor($fakeLlm, 'qwen3.5:9b', keepRecentMessages: 1);

        self::assertTrue($compactor->compact($conversation));

        $messages = $conversation->messages();
        // system + resumo + assistant(tool_calls) + tool(c1) = 4 mensagens
        self::assertCount(4, $messages);
        self::assertSame(Role::Assistant, $messages[2]->role);
        self::assertCount(1, $messages[2]->toolCalls);
        self::assertSame(Role::Tool, $messages[3]->role);
    }
}
