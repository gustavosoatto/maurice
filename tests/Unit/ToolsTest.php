<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use InvalidArgumentException;
use Maurice\Message\ToolCall;
use Maurice\Tools\GetCurrentDatetimeTool;
use Maurice\Tools\ListFilesTool;
use Maurice\Tools\ReadFileTool;
use Maurice\Tools\SafePath;
use Maurice\Tools\SearchFilesTool;
use Maurice\Tools\ToolRegistry;
use PHPUnit\Framework\TestCase;

final class ToolsTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/maurice-tools-' . uniqid('', true);
        mkdir($this->tempDir . '/sub', 0775, true);
        file_put_contents($this->tempDir . '/hello.txt', "Linha 1\nLinha 2");
        file_put_contents($this->tempDir . '/sub/nested.txt', 'Conteúdo interno');
    }

    protected function tearDown(): void
    {
        @unlink($this->tempDir . '/sub/nested.txt');
        @rmdir($this->tempDir . '/sub');
        @unlink($this->tempDir . '/hello.txt');
        @rmdir($this->tempDir);
    }

    public function testSafePathBlocksPathTraversalAndAbsolutePaths(): void
    {
        $safePath = new SafePath($this->tempDir);

        self::assertSame(realpath($this->tempDir . '/hello.txt'), $safePath->resolve('hello.txt'));

        try {
            $safePath->resolve('../');
            self::fail('Era esperado bloquear path traversal ../');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Acesso negado', $e->getMessage());
        }

        try {
            $safePath->resolve('/etc/passwd');
            self::fail('Era esperado bloquear caminho absoluto');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Acesso negado', $e->getMessage());
        }
    }

    public function testListFilesListsTreeWithDepthCeilingIndicator(): void
    {
        mkdir($this->tempDir . '/sub/deep', 0775, true);
        file_put_contents($this->tempDir . '/sub/deep/leaf.txt', 'Folha');

        try {
            $tool = new ListFilesTool(new SafePath($this->tempDir));

            // Profundidade 1: sub/ tem filhos -> sinaliza 1+
            $depth1 = $tool->execute(['path' => '.', 'max_depth' => 1]);
            self::assertStringContainsString('hello.txt', $depth1);
            self::assertStringContainsString('sub/ (...)', $depth1);
            self::assertStringContainsString('[profundidade: 1+', $depth1);

            // Profundidade 2 (padrão): entra em sub/, mas sub/deep/ ainda tem leaf.txt -> sinaliza 2+
            $depth2 = $tool->execute(['path' => '.']);
            self::assertStringContainsString('sub/nested.txt', $depth2);
            self::assertStringContainsString('sub/deep/ (...)', $depth2);
            self::assertStringContainsString('[profundidade: 2+', $depth2);

            // Profundidade 3: árvore completa -> sem indicador "+"
            $depth3 = $tool->execute(['path' => '.', 'max_depth' => 3]);
            self::assertStringContainsString('sub/deep/leaf.txt', $depth3);
            self::assertStringNotContainsString('[profundidade:', $depth3);

            // Teto de itens atingido -> sinaliza truncamento
            $capped = (new ListFilesTool(new SafePath($this->tempDir), maxEntries: 2))->execute(['path' => '.']);
            self::assertStringContainsString('[truncado em 2+ itens', $capped);
        } finally {
            @unlink($this->tempDir . '/sub/deep/leaf.txt');
            @rmdir($this->tempDir . '/sub/deep');
        }
    }

    public function testSearchFilesFindsMatchesAndIndicatesCeiling(): void
    {
        $safePath = new SafePath($this->tempDir);
        $tool = new SearchFilesTool($safePath, maxMatches: 2);

        $found = $tool->execute(['query' => 'conteúdo']);
        self::assertSame('sub/nested.txt:1: Conteúdo interno', $found);

        $multi = $tool->execute(['query' => 'linha']);
        self::assertStringContainsString('hello.txt:1: Linha 1', $multi);
        self::assertStringContainsString('hello.txt:2: Linha 2', $multi);

        // Adiciona mais ocorrências para estourar maxMatches=2
        file_put_contents($this->tempDir . '/sub/nested.txt', "Linha extra\nOutra linha");
        $capped = $tool->execute(['query' => 'linha']);
        self::assertStringContainsString('[2+ ocorrências', $capped);

        $missing = $tool->execute(['query' => 'nao_existe_xyz']);
        self::assertStringContainsString('Nenhuma ocorrência encontrada', $missing);
    }

    public function testReadFileReadsContentAndTruncatesLargeFiles(): void
    {
        $safePath = new SafePath($this->tempDir);
        $tool = new ReadFileTool($safePath, maxBytes: 10);

        $output = $tool->execute(['path' => 'hello.txt']);
        self::assertStringStartsWith("Linha 1\nLi", $output);
        self::assertStringContainsString('truncado em 10 bytes', $output);
    }

    public function testToolRegistryExecutesRegisteredToolsAndCatchesSecurityErrors(): void
    {
        $safePath = new SafePath($this->tempDir);
        $registry = new ToolRegistry(
            new GetCurrentDatetimeTool(),
            new ListFilesTool($safePath),
            new ReadFileTool($safePath),
        );

        self::assertCount(3, $registry->definitions());

        $readResult = $registry->execute(new ToolCall('c1', 'read_file', ['path' => 'sub/nested.txt']));
        self::assertSame('Conteúdo interno', $readResult);

        $blockedResult = $registry->execute(new ToolCall('c2', 'read_file', ['path' => '../../etc/passwd']));
        self::assertStringContainsString('Erro ao executar', $blockedResult);
        self::assertStringContainsString('Acesso negado', $blockedResult);

        $unknownResult = $registry->execute(new ToolCall('c3', 'delete_everything', []));
        self::assertStringContainsString('ferramenta desconhecida', $unknownResult);
    }
}
