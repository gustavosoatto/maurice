<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use InvalidArgumentException;
use Maurice\Message\ToolCall;
use Maurice\Tools\GetCurrentDatetimeTool;
use Maurice\Tools\ListFilesTool;
use Maurice\Tools\ReadFileTool;
use Maurice\Tools\SafePath;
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

    public function testListFilesListsEntriesAndDirectories(): void
    {
        $tool = new ListFilesTool(new SafePath($this->tempDir));

        self::assertSame("hello.txt\nsub/", $tool->execute(['path' => '.']));
        self::assertSame('nested.txt', $tool->execute(['path' => 'sub']));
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
