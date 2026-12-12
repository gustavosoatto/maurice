---
name: code-review
description: Use quando o usuário pedir revisão de código PHP, análise SOLID, acoplamento ou possíveis bugs.
---

# Checklist de Code Review (PHP 8.5)

1. Leia o arquivo alvo antes de opinar (nunca suponha a implementação).
2. Avalie objetivamente:
   - **Responsabilidade única e acoplamento:** há lógica de negócio misturada com I/O/infra?
   - **Tipagem e invariantes:** `strict_types`, DTOs `readonly`, validação de entradas.
   - **Tratamento de erros:** exceções de domínio claras, sem falhas silenciosas.
   - **Testabilidade:** dependências injetáveis para testes 100% offline.
3. Responda com no máximo 5 pontos priorizados por impacto, citando arquivo e linha.
