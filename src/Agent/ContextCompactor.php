<?php

declare(strict_types=1);

namespace Maurice\Agent;

use JsonException;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\LlmClientInterface;
use Maurice\Llm\LlmException;
use Maurice\Message\Message;
use Maurice\Message\Role;
use Maurice\Observability\TraceLogger;

final class ContextCompactor
{
    private const int MAX_TRANSCRIPT_CHARS = 6_000;

    public function __construct(
        private readonly LlmClientInterface $llm,
        private readonly string $model,
        private readonly int $keepRecentMessages = 4,
        private readonly ?TraceLogger $logger = null,
        private readonly int $maxSummaryTokens = 512,
    ) {}

    /**
     * Compacta o histórico da Conversation resumindo mensagens antigas com Structured Output (JSON Schema)
     * e preservando o system prompt + as últimas N mensagens recentes.
     *
     * @return bool true se houve compactação; false se o histórico ainda é curto demais.
     */
    public function compact(Conversation $conversation): bool
    {
        $all = $conversation->messages();
        $nonSystem = array_slice($all, 1);

        if (count($nonSystem) <= $this->keepRecentMessages) {
            return false;
        }

        $splitIndex = count($nonSystem) - $this->keepRecentMessages;

        // Nunca inicia o bloco recente com Role::Tool órfão (sem o assistant(tool_calls) que o originou)
        while ($splitIndex > 0 && $nonSystem[$splitIndex]->role === Role::Tool) {
            $splitIndex--;
        }

        if ($splitIndex <= 0) {
            return false;
        }

        $toSummarize = array_slice($nonSystem, 0, $splitIndex);
        $recent = array_slice($nonSystem, $splitIndex);

        $transcript = $this->formatTranscript($toSummarize);

        $request = new ChatRequest(
            model: $this->model,
            messages: [
                Message::system(
                    'Você resume históricos de conversa para economizar janela de contexto. '
                    . 'Responda exclusivamente em JSON válido seguindo o schema fornecido, em português do Brasil.',
                ),
                Message::user("Resuma os fatos e decisões relevantes do histórico abaixo:\n\n{$transcript}"),
            ],
            stream: false,
            temperature: 0.1,
            responseFormat: self::summarySchema(),
            maxTokens: $this->maxSummaryTokens,
            reasoningEffort: 'none',
        );

        $response = $this->llm->chat($request);
        $summaryText = $this->parseStructuredSummary($response->message->content);

        $conversation->replaceNonSystemMessages([
            Message::assistant("[Resumo do contexto anterior]\n{$summaryText}"),
            ...$recent,
        ]);

        $this->logger?->log('context.compacted', [
            'before_messages' => count($all),
            'after_messages' => count($conversation->messages()),
            'summarized_count' => count($toSummarize),
            'kept_recent' => count($recent),
            'summary' => $summaryText,
        ]);

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public static function summarySchema(): array
    {
        return [
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'context_summary',
                'strict' => true,
                'schema' => [
                    'type' => 'object',
                    'properties' => [
                        'summary' => [
                            'type' => 'string',
                            'description' => 'Resumo conciso em 1 a 3 frases da conversa anterior.',
                        ],
                        'key_facts' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                            'description' => 'Lista curta de fatos, nomes ou decisões importantes.',
                        ],
                    ],
                    'required' => ['summary', 'key_facts'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @param list<Message> $messages
     */
    private function formatTranscript(array $messages): string
    {
        $lines = [];
        foreach ($messages as $message) {
            if (trim($message->content) === '') {
                continue;
            }
            $content = $message->content;
            if (mb_strlen($content) > 1200) {
                $content = mb_substr($content, 0, 1200) . '… [truncado]';
            }
            $lines[] = "[{$message->role->value}]: {$content}";
        }

        $transcript = implode("\n", $lines);
        if (mb_strlen($transcript) > self::MAX_TRANSCRIPT_CHARS) {
            $transcript = mb_substr($transcript, 0, self::MAX_TRANSCRIPT_CHARS) . "\n… [histórico truncado para resumo]";
        }

        return $transcript;
    }

    private function parseStructuredSummary(string $rawJson): string
    {
        try {
            $data = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new LlmException("Structured output inválido na compactação: {$e->getMessage()}", 0, $e);
        }

        if (!is_array($data) || !is_string($data['summary'] ?? null)) {
            throw new LlmException('Structured output da compactação sem campo "summary" válido.');
        }

        $output = trim($data['summary']);
        $facts = is_array($data['key_facts'] ?? null) ? $data['key_facts'] : [];

        if ($facts !== []) {
            $bullets = array_map(static fn (mixed $f): string => '- ' . (string) $f, $facts);
            $output .= "\nFatos-chave:\n" . implode("\n", $bullets);
        }

        return $output;
    }
}
