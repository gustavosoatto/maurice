<?php

declare(strict_types=1);

namespace Maurice\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\LlmException;
use Maurice\Llm\OpenAiCompatibleClient;
use Maurice\Message\Message;
use Maurice\Message\Role;
use PHPUnit\Framework\TestCase;

final class OpenAiCompatibleClientTest extends TestCase
{
    public function testSendsExpectedPayloadAndParsesSuccessfulResponse(): void
    {
        $history = [];
        $body = json_encode([
            'choices' => [
                [
                    'message' => ['role' => 'assistant', 'content' => 'Olá, Gustavo!'],
                    'finish_reason' => 'stop',
                ],
            ],
            'usage' => [
                'prompt_tokens' => 42,
                'completion_tokens' => 10,
                'total_tokens' => 52,
            ],
        ], JSON_THROW_ON_ERROR);

        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], $body),
        ], $history);

        $response = $client->chat(new ChatRequest(
            model: 'qwen2.5:7b',
            messages: [
                Message::system('Seja conciso.'),
                Message::user('Oi'),
            ],
            temperature: 0.3,
        ));

        self::assertCount(1, $history);
        self::assertSame('POST', $history[0]['request']->getMethod());
        self::assertSame('http://127.0.0.1:11434/v1/chat/completions', (string) $history[0]['request']->getUri());

        $sentPayload = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'model' => 'qwen2.5:7b',
            'messages' => [
                ['role' => 'system', 'content' => 'Seja conciso.'],
                ['role' => 'user', 'content' => 'Oi'],
            ],
            'stream' => false,
            'temperature' => 0.3,
        ], $sentPayload);

        self::assertSame(Role::Assistant, $response->message->role);
        self::assertSame('Olá, Gustavo!', $response->message->content);
        self::assertSame('stop', $response->finishReason);
        self::assertSame(42, $response->usage->promptTokens);
        self::assertSame(10, $response->usage->completionTokens);
        self::assertSame(52, $response->usage->totalTokens);
        self::assertGreaterThanOrEqual(0.0, $response->latencyMs);
    }

    public function testRetriesOnServerError500AndSucceeds(): void
    {
        $history = [];
        $okBody = json_encode([
            'choices' => [
                ['message' => ['role' => 'assistant', 'content' => 'Recuperado!'], 'finish_reason' => 'stop'],
            ],
        ], JSON_THROW_ON_ERROR);

        $client = $this->makeClient([
            new Response(500, [], 'Internal Server Error'),
            new Response(200, ['Content-Type' => 'application/json'], $okBody),
        ], $history, maxRetries: 2);

        $response = $client->chat(new ChatRequest('qwen2.5:7b', [Message::user('Teste')]));

        self::assertCount(2, $history);
        self::assertSame('Recuperado!', $response->message->content);
    }

    public function testRetriesOnConnectionTimeoutAndThrowsWhenExhausted(): void
    {
        $history = [];
        $request = new Request('POST', 'chat/completions');

        $client = $this->makeClient([
            new ConnectException('Operation timed out', $request),
            new ConnectException('Operation timed out', $request),
            new ConnectException('Operation timed out', $request),
        ], $history, maxRetries: 2);

        try {
            $client->chat(new ChatRequest('qwen2.5:7b', [Message::user('Teste')]));
            self::fail('Era esperado lançar LlmException após esgotar retries.');
        } catch (LlmException $e) {
            self::assertCount(3, $history);
            self::assertStringContainsString('3 tentativas', $e->getMessage());
        }
    }

    public function testDoesNotRetryOnClientError404(): void
    {
        $history = [];

        $client = $this->makeClient([
            new Response(404, [], '{"error":"model not found"}'),
            new Response(200, [], '{"choices":[{"message":{"content":"nunca deve chegar aqui"}}]}'),
        ], $history, maxRetries: 2);

        try {
            $client->chat(new ChatRequest('modelo-inexistente', [Message::user('Teste')]));
            self::fail('Era esperado lançar LlmException em erro 404.');
        } catch (LlmException $e) {
            self::assertCount(1, $history);
            self::assertSame(404, $e->getCode());
        }
    }

    public function testThrowsLlmExceptionOnMalformedJsonResponse(): void
    {
        $history = [];
        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], '{json quebrado'),
        ], $history);

        $this->expectException(LlmException::class);
        $this->expectExceptionMessage('Resposta JSON inválida');

        $client->chat(new ChatRequest('qwen2.5:7b', [Message::user('Teste')]));
    }

    public function testStreamsTokensViaSseAndConsolidatesResponse(): void
    {
        $history = [];
        $sseBody = implode("\n\n", [
            'data: {"choices":[{"delta":{"role":"assistant","content":"Olá"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{"content":", Gustavo"},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{"content":"!"},"finish_reason":"stop"}]}',
            'data: {"choices":[],"usage":{"prompt_tokens":30,"completion_tokens":4,"total_tokens":34}}',
            'data: [DONE]',
        ]) . "\n\n";

        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'text/event-stream'], $sseBody),
        ], $history);

        $receivedTokens = [];
        $response = $client->chat(
            new ChatRequest('qwen2.5:7b', [Message::user('Oi')], stream: true),
            static function (string $token) use (&$receivedTokens): void {
                $receivedTokens[] = $token;
            },
        );

        $sentPayload = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($sentPayload['stream']);
        self::assertSame(['include_usage' => true], $sentPayload['stream_options']);

        self::assertSame(['Olá', ', Gustavo', '!'], $receivedTokens);
        self::assertSame('Olá, Gustavo!', $response->message->content);
        self::assertSame('stop', $response->finishReason);
        self::assertSame(30, $response->usage->promptTokens);
        self::assertSame(4, $response->usage->completionTokens);
        self::assertSame(34, $response->usage->totalTokens);
    }

    public function testParsesToolCallsInNonStreamingResponse(): void
    {
        $history = [];
        $body = json_encode([
            'choices' => [
                [
                    'message' => [
                        'role' => 'assistant',
                        'content' => '',
                        'tool_calls' => [
                            [
                                'id' => 'call_123',
                                'type' => 'function',
                                'function' => [
                                    'name' => 'get_current_datetime',
                                    'arguments' => '{}',
                                ],
                            ],
                        ],
                    ],
                    'finish_reason' => 'tool_calls',
                ],
            ],
            'usage' => ['prompt_tokens' => 164, 'completion_tokens' => 17, 'total_tokens' => 181],
        ], JSON_THROW_ON_ERROR);

        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], $body),
        ], $history);

        $response = $client->chat(new ChatRequest('qwen2.5:7b', [Message::user('Que horas são?')]));

        self::assertSame('tool_calls', $response->finishReason);
        self::assertCount(1, $response->message->toolCalls);
        self::assertSame('call_123', $response->message->toolCalls[0]->id);
        self::assertSame('get_current_datetime', $response->message->toolCalls[0]->name);
        self::assertSame([], $response->message->toolCalls[0]->arguments);
    }

    public function testParsesToolCallsInSseStreamingResponse(): void
    {
        $history = [];
        $sseBody = implode("\n\n", [
            'data: {"choices":[{"delta":{"role":"assistant","tool_calls":[{"index":0,"id":"call_sse_1","type":"function","function":{"name":"read_file","arguments":"{\"path\":"}}]},"finish_reason":null}]}',
            'data: {"choices":[{"delta":{"tool_calls":[{"index":0,"function":{"arguments":"\"README.md\"}"}}]},"finish_reason":"tool_calls"}]}',
            'data: {"choices":[],"usage":{"prompt_tokens":150,"completion_tokens":20,"total_tokens":170}}',
            'data: [DONE]',
        ]) . "\n\n";

        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'text/event-stream'], $sseBody),
        ], $history);

        $response = $client->chat(new ChatRequest('qwen2.5:7b', [Message::user('Leia README.md')], stream: true));

        self::assertSame('tool_calls', $response->finishReason);
        self::assertCount(1, $response->message->toolCalls);
        self::assertSame('call_sse_1', $response->message->toolCalls[0]->id);
        self::assertSame('read_file', $response->message->toolCalls[0]->name);
        self::assertSame(['path' => 'README.md'], $response->message->toolCalls[0]->arguments);
        self::assertSame(170, $response->usage->totalTokens);
    }

    public function testSendsResponseFormatJsonSchemaInPayload(): void
    {
        $history = [];
        $schema = [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'food_item',
                'strict' => true,
                'schema' => [
                    'type' => 'object',
                    'properties' => ['name' => ['type' => 'string']],
                    'required' => ['name'],
                ],
            ],
        ];

        $body = json_encode([
            'choices' => [
                ['message' => ['role' => 'assistant', 'content' => '{"name":"Arroz"}'], 'finish_reason' => 'stop'],
            ],
        ], JSON_THROW_ON_ERROR);

        $client = $this->makeClient([
            new Response(200, ['Content-Type' => 'application/json'], $body),
        ], $history);

        $response = $client->chat(new ChatRequest(
            model: 'qwen2.5:7b',
            messages: [Message::user('Retorne um alimento')],
            responseFormat: $schema,
        ));

        $sentPayload = json_decode((string) $history[0]['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($schema, $sentPayload['response_format']);
        self::assertSame('{"name":"Arroz"}', $response->message->content);
    }

    /**
     * @param list<Response|ConnectException> $queue
     * @param array<int, array<string, mixed>> $history
     */
    private function makeClient(array $queue, array &$history, int $maxRetries = 2): OpenAiCompatibleClient
    {
        $mock = new MockHandler($queue);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $httpClient = new Client([
            'base_uri' => 'http://127.0.0.1:11434/v1/',
            'handler' => $stack,
        ]);

        return new OpenAiCompatibleClient($httpClient, maxRetries: $maxRetries);
    }
}
