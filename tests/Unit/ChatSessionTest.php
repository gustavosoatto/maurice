<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Agent\AgentLoop;
use Maurice\Agent\ChatSession;
use Maurice\Agent\ContextCompactor;
use Maurice\Agent\Conversation;
use Maurice\Config;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\Dto\TokenUsage;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;
use Maurice\Message\Message;
use Maurice\Message\ToolCall;
use Maurice\Tools\GetCurrentDatetimeTool;
use Maurice\Tools\ToolRegistry;
use Maurice\Ui\ChatUiInterface;
use PHPUnit\Framework\TestCase;

final class ChatSessionTest extends TestCase
{
    public function testIgnoresBlankInputAndExitsOnExitCommand(): void
    {
        $session = $this->createSession($this->fakeLlm([]));
        $ui = $this->spyUi();

        self::assertTrue($session->handleInput("   \n", $ui));
        self::assertSame([], $ui->events);

        self::assertFalse($session->handleInput('/exit', $ui));
        self::assertSame([['info', 'Até mais!']], $ui->events);
    }

    public function testHandlesClearAndHistoryCommands(): void
    {
        $conversation = new Conversation('System');
        $conversation->addUser('Oi');
        $conversation->addAssistant('Olá!');

        $session = $this->createSession($this->fakeLlm([]), $conversation);
        $ui = $this->spyUi();

        self::assertTrue($session->handleInput('/history', $ui));
        self::assertCount(1, $ui->events);
        self::assertSame('history', $ui->events[0][0]);
        self::assertCount(3, $ui->events[0][1]);

        self::assertTrue($session->handleInput('/clear', $ui));
        self::assertCount(1, $conversation->messages());
        self::assertSame(['info', 'Histórico limpo.'], $ui->events[1]);
    }

    public function testStreamsTurnAndNotifiesToolCallsAndCompletion(): void
    {
        $llm = $this->fakeLlm([
            new ChatResponse(
                message: Message::assistant('', [new ToolCall('c1', 'get_current_datetime', [])]),
                usage: new TokenUsage(50, 10, 60),
                finishReason: 'tool_calls',
                latencyMs: 5.0,
            ),
            new ChatResponse(
                message: Message::assistant('Agora são 12:00.'),
                usage: new TokenUsage(80, 12, 92),
                finishReason: 'stop',
                latencyMs: 7.0,
            ),
        ]);

        $session = $this->createSession($llm);
        $ui = $this->spyUi();

        self::assertTrue($session->handleInput('Que horas são?', $ui));

        $eventTypes = array_column($ui->events, 0);
        self::assertSame(['assistant_start', 'tool_call', 'token', 'turn_complete'], $eventTypes);
        self::assertSame('get_current_datetime', $ui->events[1][1]);
        self::assertSame('Agora são 12:00.', $ui->events[2][1]);
    }

    public function testReportsLlmErrorWithoutCrashingSession(): void
    {
        $failingLlm = new class implements LlmClientInterface {
            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                throw new LlmException('Ollama offline');
            }
        };

        $session = $this->createSession($failingLlm);
        $ui = $this->spyUi();

        self::assertTrue($session->handleInput('Oi', $ui));
        self::assertSame('assistant_start', $ui->events[0][0]);
        self::assertSame(['error', 'Erro ao chamar LLM: Ollama offline'], $ui->events[1]);
    }

    public function testTriggersAutoCompactWhenPromptTokensReachThreshold(): void
    {
        $conversation = new Conversation('System');
        for ($i = 1; $i <= 5; $i++) {
            $conversation->addUser("Pergunta {$i}");
            $conversation->addAssistant("Resposta {$i}");
        }

        $llm = $this->fakeLlm([
            // Resposta do turno com promptTokens acima do threshold (compactThreshold = 256 * 0.85 = 217)
            new ChatResponse(
                message: Message::assistant('Ok!'),
                usage: new TokenUsage(300, 10, 310),
                finishReason: 'stop',
                latencyMs: 9.0,
            ),
            // Resposta do ContextCompactor (JSON Schema)
            new ChatResponse(
                message: Message::assistant(json_encode([
                    'summary' => 'Resumo da conversa.',
                    'key_facts' => ['Fato 1'],
                    'open_tasks' => [],
                ], JSON_THROW_ON_ERROR)),
                usage: new TokenUsage(100, 40, 140),
                finishReason: 'stop',
                latencyMs: 11.0,
            ),
        ]);

        $config = new Config(contextWindow: 512, maxOutputTokens: 256, compactUsageRatio: 0.85);
        $compactor = new ContextCompactor($llm, $config->model, keepRecentMessages: 2);
        $session = $this->createSession($llm, $conversation, $config, $compactor);
        $ui = $this->spyUi();

        self::assertTrue($session->handleInput('Mais uma pergunta', $ui));

        $lastEvent = $ui->events[array_key_last($ui->events)];
        self::assertSame('info', $lastEvent[0]);
        self::assertStringContainsString('Auto-compact:', $lastEvent[1]);
    }

    public function testListsRegisteredToolsOnSlashToolsCommand(): void
    {
        $session = $this->createSession($this->fakeLlm([]));
        $ui = $this->spyUi();

        self::assertTrue($session->handleInput('/tools', $ui));
        self::assertSame('info', $ui->events[0][0]);
        self::assertStringContainsString('get_current_datetime', $ui->events[0][1]);
    }

    private function createSession(
        LlmClientInterface $llm,
        ?Conversation $conversation = null,
        ?Config $config = null,
        ?ContextCompactor $compactor = null,
    ): ChatSession {
        $config ??= new Config();
        $conversation ??= new Conversation($config->systemPrompt);
        $tools = new ToolRegistry(new GetCurrentDatetimeTool());
        $loop = new AgentLoop(
            $llm,
            $conversation,
            $config->model,
            tools: $tools,
        );

        return new ChatSession($config, $conversation, $loop, $compactor, tools: $tools);
    }

    /**
     * @param list<ChatResponse> $responses
     */
    private function fakeLlm(array $responses): LlmClientInterface
    {
        return new class ($responses) implements LlmClientInterface {
            private int $index = 0;

            /** @param list<ChatResponse> $responses */
            public function __construct(private readonly array $responses) {}

            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                $response = $this->responses[$this->index++];

                if ($onToken !== null && $response->message->content !== '') {
                    $onToken($response->message->content);
                }

                return $response;
            }
        };
    }

    private function spyUi(): ChatUiInterface
    {
        return new class implements ChatUiInterface {
            /** @var list<array<int, mixed>> */
            public array $events = [];

            public function onAssistantStart(): void
            {
                $this->events[] = ['assistant_start'];
            }

            public function onToken(string $token): void
            {
                $this->events[] = ['token', $token];
            }

            public function onToolCall(ToolCall $call, string $result): void
            {
                $this->events[] = ['tool_call', $call->name, $result];
            }

            public function onTurnComplete(ChatResponse $response): void
            {
                $this->events[] = ['turn_complete', $response->finishReason];
            }

            public function onHistory(array $messages): void
            {
                $this->events[] = ['history', $messages];
            }

            public function onInfo(string $message): void
            {
                $this->events[] = ['info', $message];
            }

            public function onError(string $message): void
            {
                $this->events[] = ['error', $message];
            }
        };
    }
}
