<?php

declare(strict_types=1);

namespace Maurice\Tools;

use InvalidArgumentException;

final class SafePath
{
    private readonly string $rootRealPath;

    public function __construct(string $rootDir)
    {
        $resolved = realpath($rootDir);
        if ($resolved === false || !is_dir($resolved)) {
            throw new InvalidArgumentException("Diretório raiz inválido: {$rootDir}");
        }

        $this->rootRealPath = $resolved;
    }

    /**
     * Resolve um caminho relativo e garante que ele permanece dentro do diretório raiz
     * (bloqueia path traversal "../", caminhos absolutos e symlinks apontando para fora).
     */
    public function resolve(string $relativePath): string
    {
        $relativePath = trim($relativePath);

        if (str_starts_with($relativePath, '/') || str_contains($relativePath, "\0")) {
            throw new InvalidArgumentException('Acesso negado: caminho absoluto ou inválido não permitido.');
        }

        $candidate = $relativePath === '' || $relativePath === '.'
            ? $this->rootRealPath
            : $this->rootRealPath . DIRECTORY_SEPARATOR . $relativePath;

        $resolved = realpath($candidate);
        if ($resolved === false) {
            throw new InvalidArgumentException("Caminho não encontrado: {$relativePath}");
        }

        $rootPrefix = $this->rootRealPath . DIRECTORY_SEPARATOR;
        if ($resolved !== $this->rootRealPath && !str_starts_with($resolved, $rootPrefix)) {
            throw new InvalidArgumentException('Acesso negado: tentativa de sair do diretório permitido.');
        }

        return $resolved;
    }
}
