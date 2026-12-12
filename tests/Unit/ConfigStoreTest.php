<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use InvalidArgumentException;
use Maurice\Agent\AgentLoop;
use Maurice\Agent\ChatSession;
use Maurice\Agent\Conversation;
use Maurice\Config;
use Maurice\ConfigStore;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\LlmClientInterface;
use Maurice\Message\ToolCall;
use Maurice\Ui\ChatUiInterface;
use PHPUnit\Framework\TestCase;

final class ConfigStoreTest extends TestCase
{
    private string $envPath;
    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->envPath = sys_get_temp_dir() . '/maurice-env-' . uniqid('', true) . '.env';
        foreach (ConfigStore::KEY_MAP as $envKey) {
            $this->envBackup[$envKey] = $_ENV[$envKey] ?? null;
        }
    }

    protected function tearDown(): void
    {
        @unlink($this->envPath);
        foreach ($this->envBackup as $envKey => $value) {
            if ($value === null) {
                unset($_ENV[$envKey]);
                putenv($envKey);
            } else {
                $_ENV[$envKey] = $value;
                putenv("{$envKey}={$value}");
            }
        }
    }

    public function testSetsUpdatesQuotesAndUnsetsEnvKeys(): void
    {
        file_put_contents($this->envPath, "# Comentário\nMAURICE_MODEL=qwen2.5:7b\n");

        $store = new ConfigStore($this->envPath);

        $saved = $store->set('model', 'qwen2.5:14b');
        self::assertSame(['envKey' => 'MAURICE_MODEL', 'value' => 'qwen2.5:14b'], $saved);

        $store->set('max_iterations', '15');
        $store->set('system_prompt', 'Assistente PHP conciso');

        $content = (string) file_get_contents($this->envPath);
        self::assertStringContainsString('# Comentário', $content);
        self::assertStringContainsString('MAURICE_MODEL=qwen2.5:14b', $content);
        self::assertStringContainsString('MAURICE_MAX_ITERATIONS=15', $content);
        self::assertStringContainsString('MAURICE_SYSTEM_PROMPT="Assistente PHP conciso"', $content);

        $removed = $store->unset('system_prompt');
        self::assertSame('MAURICE_SYSTEM_PROMPT', $removed);
        self::assertStringNotContainsString('MAURICE_SYSTEM_PROMPT', (string) file_get_contents($this->envPath));
    }

    public function testRejectsUnknownKeyAndInvalidIntegerValue(): void
    {
        $store = new ConfigStore($this->envPath);

        try {
            $store->set('nao_existe', '123');
            self::fail('Era esperado rejeitar chave desconhecida.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Chave desconhecida', $e->getMessage());
        }

        try {
            $store->set('context_window', '100');
            self::fail('Era esperado rejeitar context_window abaixo do mínimo.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('no mínimo 512', $e->getMessage());
        }
    }

    public function testChatSessionHandlesConfigListAndSet(): void
    {
        $store = new ConfigStore($this->envPath);
        $config = new Config();
        $conversation = new Conversation($config->systemPrompt);
        $dummyLlm = new class implements LlmClientInterface {
            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                throw new \RuntimeException('Não deveria chamar LLM');
            }
        };

        $session = new ChatSession($config, $conversation, new AgentLoop($dummyLlm, $conversation, $config->model), configStore: $store);

        $messages = [];
        $ui = new class ($messages) implements ChatUiInterface {
            /** @param list<array{0: string, 1: string}> $messages */
            public function __construct(public array &$messages) {}
            public function onAssistantStart(): void {}
            public function onToken(string $token): void {}
            public function onToolCall(ToolCall $call, string $result): void {}
            public function onTurnComplete(ChatResponse $response): void {}
            public function onHistory(array $messages): void {}
            public function onInfo(string $message): void { $this->messages[] = ['info', $message]; }
            public function onError(string $message): void { $this->messages[] = ['error', $message]; }
        };

        self::assertTrue($session->handleInput('/config', $ui));
        self::assertSame('info', $messages[0][0]);
        self::assertStringContainsString('max_iterations     = 12', $messages[0][1]);

        self::assertTrue($session->handleInput('/config set max_iterations 20', $ui));
        self::assertSame('info', $messages[1][0]);
        self::assertStringContainsString('MAURICE_MAX_ITERATIONS=20', $messages[1][1]);
        self::assertSame(20, $session->config()->maxIterations);
    }
}
