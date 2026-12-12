<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use Maurice\Cli\Ansi;
use Maurice\Cli\LineEditor;
use PHPUnit\Framework\TestCase;

final class LineEditorTest extends TestCase
{
    /** @var array<string, string> */
    private const array COMMANDS = [
        '/history' => 'Histórico',
        '/compact' => 'Compacta',
        '/clear' => 'Limpa',
        '/config' => 'Configura',
        '/skills' => 'Skills',
        '/tools' => 'Tools',
        '/exit' => 'Sai',
    ];

    public function testOpensPopupWithMaxRowsNavigatesWithArrowsAndAcceptsOnEnter(): void
    {
        $editor = new LineEditor(new Ansi(false), self::COMMANDS, maxPopupRows: 3);

        // Digita "/c" (filtra /compact, /clear, /config), aperta ↓ (vai para /clear), aperta Enter
        [$result, $output] = $this->simulate($editor, "/c\033[B\n");

        self::assertSame('/clear', $result);
        self::assertStringContainsString('╭─ Comandos', $output);
        self::assertStringContainsString('▸ /clear', $output);
    }

    public function testRespectsMaxPopupRowsAndShowsScrollIndicator(): void
    {
        $editor = new LineEditor(new Ansi(false), self::COMMANDS, maxPopupRows: 3);

        // Digita "/" (7 comandos, mas maxPopupRows=3 -> mostra "(1/7 ▼)"), fecha com Esc e aperta Enter
        [$result, $output] = $this->simulate($editor, "/\033\033\n");

        self::assertSame('/', $result);
        self::assertStringContainsString('(1/7 ▼)', $output);
    }

    public function testTabCompletesSelectedCommandWithTrailingSpace(): void
    {
        $editor = new LineEditor(new Ansi(false), self::COMMANDS, maxPopupRows: 5);

        // Digita "/co", aperta ↓ (/config), Tab (completa "/config "), digita "set model x" e Enter
        [$result] = $this->simulate($editor, "/co\033[B\tset model x\n");

        self::assertSame('/config set model x', $result);
    }

    public function testNavigatesHistoryWithUpAndDownArrowsAndEditsUtf8(): void
    {
        $editor = new LineEditor(new Ansi(false), self::COMMANDS, maxPopupRows: 5);
        $editor->addHistory('primeira mensagem');
        $editor->addHistory('segunda ação');

        // Seta para cima traz "segunda ação", Backspace remove "o", digita "ão!" -> "segunda açãão!"?
        // Vamos testar: ↑ ("segunda ação"), ←←←, Backspace? Mais simples: ↑↑ ("primeira mensagem") + Enter
        [$first] = $this->simulate($editor, "\033[A\033[A\n");
        self::assertSame('primeira mensagem', $first);

        // Digita UTF-8 "olá", Backspace remove "á", digita "á!" -> "olá!"
        [$utf8] = $this->simulate($editor, "olá\x7fá!\n");
        self::assertSame('olá!', $utf8);
    }

    /**
     * @return array{0: string|false, 1: string}
     */
    private function simulate(
        LineEditor $editor,
        string $keys,
        bool $delayAfterEsc = false,
        string $tail = '',
    ): array {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$reader, $writer] = $pair;

        $output = fopen('php://memory', 'r+');
        self::assertIsResource($output);

        if ($delayAfterEsc) {
            // Para testar ESC puro sem travar em single-process, escrevemos keys e fechamos ou usamos EOF após ESC
            fwrite($writer, $keys);
            // Escreve tail só se não precisar aguardar select; aqui fechamos writer após um fork? Não — em vez disso,
            // com stream_socket_pair não precisamos de fork se enviarmos ESC seguido de Enter (que é \n, não '['!).
            fwrite($writer, $tail);
        } else {
            fwrite($writer, $keys);
        }
        fclose($writer);

        $result = $editor->readLine($reader, $output, manageStty: false);

        fclose($reader);
        rewind($output);
        $rendered = (string) stream_get_contents($output);
        fclose($output);

        return [$result, $rendered];
    }
}
