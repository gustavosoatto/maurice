<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Agent\AgentLoop;
use Maurice\Agent\ChatSession;
use Maurice\Agent\Conversation;
use Maurice\Cli\TerminalChat;
use Maurice\Config;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\Dto\TokenUsage;
use Maurice\Llm\LlmClientInterface;
use Maurice\Message\Message;
use Maurice\Message\ToolCall;
use Maurice\Tools\GetCurrentDatetimeTool;
use Maurice\Tools\ToolRegistry;
use PHPUnit\Framework\TestCase;

final class TerminalChatTest extends TestCase
{
    public function testRendersBannerHelpAndExitsCleanly(): void
    {
        [$output] = $this->runCli(
            inputLines: ['/help', '/exit'],
            responses: [],
            workspace: '/tmp/maurice-test',
        );

        self::assertStringContainsString('Maurice', $output);
        self::assertStringContainsString('qwen2.5:7b', $output);
        self::assertStringContainsString('/tmp/maurice-test', $output);
        self::assertStringContainsString('Comandos disponíveis', $output);
        self::assertStringContainsString('/verbose', $output);
        self::assertStringContainsString('Até mais!', $output);
    }

    public function testCollapsesToolOutputByDefaultAndExpandsWhenVerboseIsToggled(): void
    {
        $toolResponse = new ChatResponse(
            message: Message::assistant('', [new ToolCall('c1', 'get_current_datetime', [])]),
            usage: new TokenUsage(100, 10, 110),
            finishReason: 'tool_calls',
            latencyMs: 12.0,
        );
        $finalResponse = new ChatResponse(
            message: Message::assistant('Pronto!'),
            usage: new TokenUsage(307, 15, 322),
            finishReason: 'stop',
            latencyMs: 42.0,
        );

        // 1º turno: verbose OFF (não imprime a linha "│ 20...")
        // 2º turno: ativa /verbose e roda de novo (expande resultado com "│ ")
        [$output] = $this->runCli(
            inputLines: ['Que horas são?', '/verbose', 'De novo', '/exit'],
            responses: [$toolResponse, $finalResponse, $toolResponse, $finalResponse],
        );

        self::assertStringContainsString('✓ get_current_datetime()', $output);
        self::assertStringContainsString('◆ Maurice', $output);
        self::assertStringContainsString('Pronto!', $output);
        self::assertStringContainsString('ctx [█░░░░░░░░░] 10% (307/3072)', $output);
        self::assertStringContainsString('Modo verbose ativado', $output);
        self::assertStringContainsString('    │ ', $output);
    }

    public function testEmitsAnsiEscapeCodesOnlyWhenColorEnabled(): void
    {
        [$plain] = $this->runCli(inputLines: ['/exit'], responses: [], useColor: false);
        [$colored] = $this->runCli(inputLines: ['/exit'], responses: [], useColor: true);

        self::assertStringNotContainsString("\033[", $plain);
        self::assertStringContainsString("\033[", $colored);
    }

    /**
     * @param list<string> $inputLines
     * @param list<ChatResponse> $responses
     * @return array{0: string, 1: string}
     */
    private function runCli(
        array $inputLines,
        array $responses,
        bool $verbose = false,
        bool $useColor = false,
        string $workspace = '/workspace',
    ): array {
        $input = fopen('php://memory', 'r+');
        $output = fopen('php://memory', 'r+');
        $error = fopen('php://memory', 'r+');
        self::assertIsResource($input);
        self::assertIsResource($output);
        self::assertIsResource($error);

        fwrite($input, implode("\n", $inputLines) . "\n");
        rewind($input);

        $llm = new class ($responses) implements LlmClientInterface {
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

        $config = new Config(contextWindow: 4096, maxOutputTokens: 1024);
        $conversation = new Conversation($config->systemPrompt);
        $loop = new AgentLoop(
            $llm,
            $conversation,
            $config->model,
            tools: new ToolRegistry(new GetCurrentDatetimeTool()),
        );
        $session = new ChatSession($config, $conversation, $loop);

        $chat = new TerminalChat(
            $session,
            input: $input,
            output: $output,
            error: $error,
            verbose: $verbose,
            useColor: $useColor,
            workspace: $workspace,
        );
        $chat->start();

        rewind($output);
        rewind($error);

        $stdout = (string) stream_get_contents($output);
        $stderr = (string) stream_get_contents($error);

        fclose($input);
        fclose($output);
        fclose($error);

        return [$stdout, $stderr];
    }
}
