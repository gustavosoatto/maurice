<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\Dto\TokenUsage;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;
use Maurice\Message\Message;
use Maurice\Observability\LoggingLlmClient;
use Maurice\Observability\TraceLogger;
use PHPUnit\Framework\TestCase;

final class LoggingLlmClientTest extends TestCase
{
    public function testLogsRequestAndResponseWithoutAlteringResult(): void
    {
        $logFile = sys_get_temp_dir() . '/maurice-test-' . uniqid('', true) . '.log';

        try {
            $inner = new class implements LlmClientInterface {
                public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
                {
                    return new ChatResponse(
                        message: Message::assistant('Resposta teste'),
                        usage: new TokenUsage(10, 5, 15),
                        finishReason: 'stop',
                        latencyMs: 42.0,
                    );
                }
            };

            $client = new LoggingLlmClient($inner, new TraceLogger($logFile));
            $response = $client->chat(new ChatRequest('qwen2.5:7b', [Message::user('Oi')]));

            self::assertSame('Resposta teste', $response->message->content);
            self::assertFileExists($logFile);

            $content = (string) file_get_contents($logFile);
            self::assertStringContainsString('LLM.REQUEST', $content);
            self::assertStringContainsString('LLM.RESPONSE', $content);
            self::assertStringContainsString('Resposta teste', $content);
        } finally {
            @unlink($logFile);
        }
    }

    public function testLogsErrorAndRethrowsLlmException(): void
    {
        $logFile = sys_get_temp_dir() . '/maurice-test-' . uniqid('', true) . '.log';

        try {
            $inner = new class implements LlmClientInterface {
                public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
                {
                    throw new LlmException('Timeout simulado', 504);
                }
            };

            $client = new LoggingLlmClient($inner, new TraceLogger($logFile));

            try {
                $client->chat(new ChatRequest('qwen2.5:7b', [Message::user('Oi')]));
                self::fail('Era esperado relançar LlmException.');
            } catch (LlmException $e) {
                self::assertSame('Timeout simulado', $e->getMessage());
            }

            $content = (string) file_get_contents($logFile);
            self::assertStringContainsString('LLM.REQUEST', $content);
            self::assertStringContainsString('LLM.ERROR', $content);
            self::assertStringContainsString('Timeout simulado', $content);
        } finally {
            @unlink($logFile);
        }
    }

    public function testTruncatesPreviousSessionLogWhenTruncateIsEnabled(): void
    {
        $logFile = sys_get_temp_dir() . '/maurice-test-' . uniqid('', true) . '.log';

        try {
            $firstSession = new TraceLogger($logFile);
            $firstSession->log('session.old', ['msg' => 'sessão anterior']);

            $newSession = new TraceLogger($logFile, truncate: true);
            $newSession->log('session.new', ['msg' => 'sessão atual']);

            $content = (string) file_get_contents($logFile);
            self::assertStringNotContainsString('sessão anterior', $content);
            self::assertStringContainsString('sessão atual', $content);
        } finally {
            @unlink($logFile);
        }
    }
}
