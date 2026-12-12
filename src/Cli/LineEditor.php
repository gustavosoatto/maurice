<?php

declare(strict_types=1);

namespace Maurice\Cli;

final class LineEditor
{
    /** @var list<string> */
    private array $history = [];

    /**
     * @param array<string, string> $commands Mapa de comando (ex.: '/config') => descrição curta.
     */
    public function __construct(
        private readonly Ansi $ansi,
        private readonly array $commands,
        private readonly int $maxPopupRows = 5,
    ) {}

    /**
     * Lê uma linha interativa em modo raw (TTY) com popup de autocomplete acima do prompt.
     *
     * @param resource $input
     * @param resource $output
     */
    public function readLine($input, $output, bool $manageStty = true): string|false
    {
        $savedStty = null;
        if ($manageStty) {
            $savedStty = trim((string) @shell_exec('stty -g < /dev/tty 2>/dev/null'));
            if ($savedStty !== '') {
                @shell_exec('stty -icanon -echo -isig < /dev/tty 2>/dev/null');
            }
        }

        try {
            return $this->editLoop($input, $output);
        } finally {
            if ($manageStty && $savedStty !== null && $savedStty !== '') {
                @shell_exec('stty ' . escapeshellarg($savedStty) . ' < /dev/tty 2>/dev/null');
            }
        }
    }

    public function addHistory(string $entry): void
    {
        $trimmed = trim($entry);
        if ($trimmed === '') {
            return;
        }

        $last = $this->history !== [] ? $this->history[count($this->history) - 1] : null;
        if ($last === $trimmed) {
            return;
        }

        $this->history[] = $trimmed;
    }

    /**
     * @param resource $input
     * @param resource $output
     */
    private function editLoop($input, $output): string|false
    {
        $buffer = '';
        $cursor = 0; // posição em caracteres (UTF-8)
        $historyIndex = count($this->history);
        $draft = '';
        $popupDismissed = false;
        $selectedIndex = 0;
        $renderedAboveLines = 0;

        $this->render($output, $buffer, $cursor, [], 0, $renderedAboveLines);

        while (true) {
            $key = $this->readKey($input);

            if ($key === null) {
                $this->clearAndFinalize($output, $buffer, $renderedAboveLines, false);

                return false;
            }

            if ($key === 'CTRL_C') {
                $this->clearAndFinalize($output, $buffer . '^C', $renderedAboveLines, true);

                return false;
            }

            if ($key === 'CTRL_D') {
                if ($buffer === '') {
                    $this->clearAndFinalize($output, '', $renderedAboveLines, false);

                    return false;
                }
                continue;
            }

            $matches = $popupDismissed ? [] : $this->matchingCommands($buffer);
            $popupOpen = $matches !== [];

            if ($key === 'ENTER') {
                if ($popupOpen && isset($matches[$selectedIndex])) {
                    $buffer = $matches[$selectedIndex]['cmd'];
                }
                $this->clearAndFinalize($output, $buffer, $renderedAboveLines, true);

                return $buffer;
            }

            if ($key === 'TAB') {
                if ($popupOpen && isset($matches[$selectedIndex])) {
                    $buffer = $matches[$selectedIndex]['cmd'] . ' ';
                    $cursor = mb_strlen($buffer);
                    $popupDismissed = true;
                    $selectedIndex = 0;
                }
            } elseif ($key === 'ESC') {
                $popupDismissed = true;
                $selectedIndex = 0;
            } elseif ($key === 'UP') {
                if ($popupOpen) {
                    $selectedIndex = ($selectedIndex - 1 + count($matches)) % count($matches);
                } elseif ($historyIndex > 0) {
                    if ($historyIndex === count($this->history)) {
                        $draft = $buffer;
                    }
                    $historyIndex--;
                    $buffer = $this->history[$historyIndex];
                    $cursor = mb_strlen($buffer);
                    $popupDismissed = true;
                }
            } elseif ($key === 'DOWN') {
                if ($popupOpen) {
                    $selectedIndex = ($selectedIndex + 1) % count($matches);
                } elseif ($historyIndex < count($this->history)) {
                    $historyIndex++;
                    $buffer = $historyIndex === count($this->history) ? $draft : $this->history[$historyIndex];
                    $cursor = mb_strlen($buffer);
                    $popupDismissed = true;
                }
            } elseif ($key === 'LEFT') {
                if ($cursor > 0) {
                    $cursor--;
                }
            } elseif ($key === 'RIGHT') {
                if ($cursor < mb_strlen($buffer)) {
                    $cursor++;
                }
            } elseif ($key === 'HOME' || $key === 'CTRL_A') {
                $cursor = 0;
            } elseif ($key === 'END' || $key === 'CTRL_E') {
                $cursor = mb_strlen($buffer);
            } elseif ($key === 'CTRL_U') {
                $buffer = mb_substr($buffer, $cursor);
                $cursor = 0;
                $popupDismissed = false;
                $selectedIndex = 0;
            } elseif ($key === 'CTRL_W') {
                $before = mb_substr($buffer, 0, $cursor);
                $after = mb_substr($buffer, $cursor);
                $trimmedBefore = preg_replace('/\S+\s*$/u', '', $before) ?? '';
                $buffer = $trimmedBefore . $after;
                $cursor = mb_strlen($trimmedBefore);
                $popupDismissed = false;
                $selectedIndex = 0;
            } elseif ($key === 'BACKSPACE') {
                if ($cursor > 0) {
                    $buffer = mb_substr($buffer, 0, $cursor - 1) . mb_substr($buffer, $cursor);
                    $cursor--;
                    $popupDismissed = false;
                    $selectedIndex = 0;
                }
            } elseif ($key === 'DELETE') {
                if ($cursor < mb_strlen($buffer)) {
                    $buffer = mb_substr($buffer, 0, $cursor) . mb_substr($buffer, $cursor + 1);
                    $popupDismissed = false;
                    $selectedIndex = 0;
                }
            } elseif (str_starts_with($key, 'CHAR:')) {
                $char = substr($key, 5);
                $buffer = mb_substr($buffer, 0, $cursor) . $char . mb_substr($buffer, $cursor);
                $cursor += mb_strlen($char);
                $popupDismissed = false;
                $selectedIndex = 0;
            }

            $nextMatches = $popupDismissed ? [] : $this->matchingCommands($buffer);
            if ($selectedIndex >= count($nextMatches)) {
                $selectedIndex = max(0, count($nextMatches) - 1);
            }

            $this->render($output, $buffer, $cursor, $nextMatches, $selectedIndex, $renderedAboveLines);
        }
    }

    /**
     * @return list<array{cmd: string, desc: string}>
     */
    public function matchingCommands(string $buffer): array
    {
        if ($buffer === '' || !str_starts_with($buffer, '/') || str_contains($buffer, ' ')) {
            return [];
        }

        $needle = strtolower($buffer);
        $matches = [];

        foreach ($this->commands as $cmd => $desc) {
            if (str_starts_with(strtolower($cmd), $needle)) {
                $matches[] = ['cmd' => $cmd, 'desc' => $desc];
            }
        }

        return $matches;
    }

    /**
     * @param resource $output
     * @param list<array{cmd: string, desc: string}> $matches
     */
    private function render(
        $output,
        string $buffer,
        int $cursor,
        array $matches,
        int $selectedIndex,
        int &$renderedAboveLines,
    ): void {
        $out = '';

        if ($renderedAboveLines > 0) {
            $out .= "\033[{$renderedAboveLines}A";
        }
        $out .= "\r\033[J";

        $popupLines = $this->buildPopupLines($matches, $selectedIndex);
        $renderedAboveLines = count($popupLines);

        foreach ($popupLines as $line) {
            $out .= $line . "\n";
        }

        $out .= $this->ansi->boldCyan('❯ ') . $buffer;

        $col = 2 + $cursor;
        $out .= "\r\033[{$col}C";

        fwrite($output, $out);
        fflush($output);
    }

    /**
     * @param resource $output
     */
    private function clearAndFinalize($output, string $finalText, int &$renderedAboveLines, bool $newline): void
    {
        $out = '';
        if ($renderedAboveLines > 0) {
            $out .= "\033[{$renderedAboveLines}A";
            $renderedAboveLines = 0;
        }
        $out .= "\r\033[J" . $this->ansi->boldCyan('❯ ') . $finalText . ($newline ? "\n" : '');

        fwrite($output, $out);
        fflush($output);
    }

    /**
     * @param list<array{cmd: string, desc: string}> $matches
     * @return list<string>
     */
    private function buildPopupLines(array $matches, int $selectedIndex): array
    {
        $total = count($matches);
        if ($total === 0) {
            return [];
        }

        $visibleCount = min($this->maxPopupRows, $total);
        $start = 0;
        if ($selectedIndex >= $visibleCount) {
            $start = $selectedIndex - $visibleCount + 1;
        }
        $end = $start + $visibleCount;

        $hasAbove = $start > 0;
        $hasBelow = $end < $total;
        $counter = $total > $visibleCount
            ? sprintf(' (%d/%d%s%s)', $selectedIndex + 1, $total, $hasAbove ? ' ▲' : '', $hasBelow ? ' ▼' : '')
            : '';

        $lines = [
            $this->ansi->gray('╭─ ') . $this->ansi->dim('Comandos' . $counter) . ' ' . $this->ansi->gray('──────────────────────────────────────────'),
        ];

        for ($i = $start; $i < $end; $i++) {
            $item = $matches[$i];
            $isSelected = $i === $selectedIndex;
            $cmdPadded = str_pad($item['cmd'], 11);
            $desc = mb_strlen($item['desc']) > 46 ? mb_substr($item['desc'], 0, 46) . '…' : $item['desc'];

            if ($isSelected) {
                $lines[] = $this->ansi->gray('│ ')
                    . $this->ansi->boldCyan('▸ ' . $cmdPadded)
                    . ' '
                    . $this->ansi->bold($desc);
            } else {
                $lines[] = $this->ansi->gray('│ ')
                    . '  '
                    . $this->ansi->cyan($cmdPadded)
                    . ' '
                    . $this->ansi->dim($desc);
            }
        }

        $lines[] = $this->ansi->gray('╰─ ') . $this->ansi->dim('↑↓ navegar · Tab completar · Enter executar · Esc fechar') . ' ' . $this->ansi->gray('─');

        return $lines;
    }

    /**
     * @param resource $input
     */
    private function readKey($input): ?string
    {
        $ch = fread($input, 1);
        if ($ch === false || $ch === '') {
            return null;
        }

        $ord = ord($ch);

        if ($ord === 3) {
            return 'CTRL_C';
        }
        if ($ord === 4) {
            return 'CTRL_D';
        }
        if ($ord === 1) {
            return 'CTRL_A';
        }
        if ($ord === 5) {
            return 'CTRL_E';
        }
        if ($ord === 21) {
            return 'CTRL_U';
        }
        if ($ord === 23) {
            return 'CTRL_W';
        }
        if ($ord === 9) {
            return 'TAB';
        }
        if ($ord === 10 || $ord === 13) {
            return 'ENTER';
        }
        if ($ord === 127 || $ord === 8) {
            return 'BACKSPACE';
        }

        if ($ord === 27) {
            return $this->readEscapeSequence($input);
        }

        if ($ord < 32) {
            return '';
        }

        // Lê bytes extras para caracteres UTF-8 multibyte (acentos, etc.)
        $extraBytes = 0;
        if (($ord & 0xE0) === 0xC0) {
            $extraBytes = 1;
        } elseif (($ord & 0xF0) === 0xE0) {
            $extraBytes = 2;
        } elseif (($ord & 0xF8) === 0xF0) {
            $extraBytes = 3;
        }

        if ($extraBytes > 0) {
            $rest = fread($input, $extraBytes);
            if ($rest !== false) {
                $ch .= $rest;
            }
        }

        return 'CHAR:' . $ch;
    }

    /**
     * @param resource $input
     */
    private function readEscapeSequence($input): string
    {
        $read = [$input];
        $write = null;
        $except = null;

        // Se não chegar nada em 25ms após ESC, foi a tecla Esc pura
        $ready = @stream_select($read, $write, $except, 0, 25_000);
        if ($ready === false || $ready === 0) {
            return 'ESC';
        }

        $next = fread($input, 1);
        if ($next !== '[' && $next !== 'O') {
            return 'ESC';
        }

        $seq = '';
        while (true) {
            $b = fread($input, 1);
            if ($b === false || $b === '') {
                break;
            }
            $seq .= $b;
            if (ctype_alpha($b) || $b === '~') {
                break;
            }
            if (strlen($seq) >= 6) {
                break;
            }
        }

        return match ($seq) {
            'A' => 'UP',
            'B' => 'DOWN',
            'C' => 'RIGHT',
            'D' => 'LEFT',
            'H', '1~', '7~' => 'HOME',
            'F', '4~', '8~' => 'END',
            '3~' => 'DELETE',
            default => '',
        };
    }
}
