<?php

declare(strict_types=1);

namespace Maurice\Llm;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\ServerException;
use JsonException;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\Dto\TokenUsage;
use Maurice\Message\Message;
use Maurice\Message\ToolCall;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

final class OpenAiCompatibleClient implements LlmClientInterface
{
    public function __construct(
        private readonly Client $httpClient,
        private readonly int $maxRetries = 2,
    ) {}

    public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
    {
        $startedAt = hrtime(true);
        $response = $this->sendWithRetries($request);

        if ($request->stream) {
            return $this->parseStreamResponse($response->getBody(), $startedAt, $onToken);
        }

        $latencyMs = (hrtime(true) - $startedAt) / 1_000_000;

        return $this->parseResponse($response, $latencyMs);
    }

    private function sendWithRetries(ChatRequest $request): ResponseInterface
    {
        $attempts = 0;

        while (true) {
            try {
                return $this->httpClient->post('chat/completions', [
                    'json' => $request->toPayload(),
                    'stream' => $request->stream,
                ]);
            } catch (ClientException $e) {
                $status = $e->getResponse()->getStatusCode();

                throw new LlmException(
                    "Erro HTTP {$status} na API da LLM: {$e->getMessage()}",
                    $status,
                    $e,
                );
            } catch (ConnectException|ServerException $e) {
                if ($attempts >= $this->maxRetries) {
                    throw new LlmException(
                        'Falha após ' . ($attempts + 1) . " tentativas na API da LLM: {$e->getMessage()}",
                        (int) $e->getCode(),
                        $e,
                    );
                }

                $attempts++;
            } catch (GuzzleException $e) {
                throw new LlmException(
                    "Erro de transporte HTTP na API da LLM: {$e->getMessage()}",
                    (int) $e->getCode(),
                    $e,
                );
            }
        }
    }

    private function parseResponse(ResponseInterface $response, float $latencyMs): ChatResponse
    {
        try {
            $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new LlmException("Resposta JSON inválida da LLM: {$e->getMessage()}", 0, $e);
        }

        if (!is_array($data) || !isset($data['choices'][0]['message']) || !is_array($data['choices'][0]['message'])) {
            throw new LlmException('Resposta da LLM sem choices[0].message válido.');
        }

        $rawMessage = $data['choices'][0]['message'];
        $toolCalls = $this->parseToolCalls($rawMessage['tool_calls'] ?? []);

        $rawContent = $rawMessage['content'] ?? null;
        if (!is_string($rawContent) && $toolCalls === []) {
            throw new LlmException('Resposta da LLM sem choices[0].message.content válido.');
        }

        $content = is_string($rawContent) ? $rawContent : '';
        $finishReason = is_string($data['choices'][0]['finish_reason'] ?? null)
            ? $data['choices'][0]['finish_reason']
            : 'unknown';
        $usage = is_array($data['usage'] ?? null)
            ? TokenUsage::fromArray($data['usage'])
            : new TokenUsage();

        return new ChatResponse(
            message: Message::assistant($content, $toolCalls),
            usage: $usage,
            finishReason: $finishReason,
            latencyMs: $latencyMs,
        );
    }

    /**
     * @param null|callable(string): void $onToken
     */
    private function parseStreamResponse(StreamInterface $stream, int $startedAt, ?callable $onToken): ChatResponse
    {
        $buffer = '';
        $fullContent = '';
        $finishReason = 'unknown';
        $usage = new TokenUsage();
        /** @var array<int, array{id: string, name: string, arguments: string}> $streamedToolCalls */
        $streamedToolCalls = [];

        while (!$stream->eof()) {
            $chunk = $stream->read(1024);

            if ($chunk === '') {
                continue;
            }

            $buffer .= $chunk;

            while (($newlinePos = strpos($buffer, "\n")) !== false) {
                $line = trim(substr($buffer, 0, $newlinePos));
                $buffer = substr($buffer, $newlinePos + 1);

                if ($line === '' || !str_starts_with($line, 'data:')) {
                    continue;
                }

                $payload = trim(substr($line, 5));

                if ($payload === '[DONE]') {
                    break 2;
                }

                try {
                    $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    throw new LlmException("Chunk SSE JSON inválido da LLM: {$e->getMessage()}", 0, $e);
                }

                if (!is_array($event)) {
                    continue;
                }

                $delta = $event['choices'][0]['delta']['content'] ?? null;
                if (is_string($delta) && $delta !== '') {
                    $fullContent .= $delta;

                    if ($onToken !== null) {
                        $onToken($delta);
                    }
                }

                $deltaToolCalls = $event['choices'][0]['delta']['tool_calls'] ?? null;
                if (is_array($deltaToolCalls)) {
                    foreach ($deltaToolCalls as $rawCall) {
                        if (!is_array($rawCall)) {
                            continue;
                        }

                        $index = (int) ($rawCall['index'] ?? 0);
                        $streamedToolCalls[$index] ??= ['id' => '', 'name' => '', 'arguments' => ''];

                        if (is_string($rawCall['id'] ?? null)) {
                            $streamedToolCalls[$index]['id'] .= $rawCall['id'];
                        }
                        if (is_string($rawCall['function']['name'] ?? null)) {
                            $streamedToolCalls[$index]['name'] .= $rawCall['function']['name'];
                        }
                        if (is_string($rawCall['function']['arguments'] ?? null)) {
                            $streamedToolCalls[$index]['arguments'] .= $rawCall['function']['arguments'];
                        }
                    }
                }

                if (is_string($event['choices'][0]['finish_reason'] ?? null)) {
                    $finishReason = $event['choices'][0]['finish_reason'];
                }

                if (is_array($event['usage'] ?? null)) {
                    $usage = TokenUsage::fromArray($event['usage']);
                }
            }
        }

        $toolCalls = [];
        ksort($streamedToolCalls);
        foreach ($streamedToolCalls as $assembled) {
            $toolCalls[] = new ToolCall(
                id: $assembled['id'],
                name: $assembled['name'],
                arguments: $this->decodeArguments($assembled['arguments']),
            );
        }

        $latencyMs = (hrtime(true) - $startedAt) / 1_000_000;

        return new ChatResponse(
            message: Message::assistant($fullContent, $toolCalls),
            usage: $usage,
            finishReason: $finishReason,
            latencyMs: $latencyMs,
        );
    }

    /**
     * @param mixed $rawToolCalls
     * @return list<ToolCall>
     */
    private function parseToolCalls(mixed $rawToolCalls): array
    {
        if (!is_array($rawToolCalls)) {
            return [];
        }

        $calls = [];
        foreach ($rawToolCalls as $rawCall) {
            if (!is_array($rawCall) || !is_array($rawCall['function'] ?? null)) {
                continue;
            }

            $calls[] = new ToolCall(
                id: (string) ($rawCall['id'] ?? ''),
                name: (string) ($rawCall['function']['name'] ?? ''),
                arguments: $this->decodeArguments($rawCall['function']['arguments'] ?? '{}'),
            );
        }

        return $calls;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeArguments(mixed $rawArguments): array
    {
        if (is_array($rawArguments)) {
            return $rawArguments;
        }

        if (!is_string($rawArguments) || trim($rawArguments) === '') {
            return [];
        }

        try {
            $decoded = json_decode($rawArguments, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new LlmException("Argumentos JSON inválidos em tool_call: {$e->getMessage()}", 0, $e);
        }

        return is_array($decoded) ? $decoded : [];
    }
}
