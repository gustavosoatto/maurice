# Guia de Testes & Benchmarks — Maurice

Este documento define os **dois níveis de validação** que guiam a evolução do Maurice para garantir que novas features (tools, prompts, skills, compactação, permissões, Swoole) realmente melhorem o harness sem introduzir regressões.

---

## 1. Nível 1 — Suíte Determinística Offline (Obrigatória a cada mudança)

```bash
vendor/bin/phpunit
```

- **Regra:** 100% offline, determinística e instantânea (< 0,1s), sem depender do Ollama ligado.
- **O que protege:**
  - Contratos HTTP/SSE, retries seguros e erros (`OpenAiCompatibleClientTest` com `GuzzleHttp\Handler\MockHandler`).
  - Segurança de caminhos (`SafePath`), árvore com teto `N+` (`ListFilesTool`) e busca grep (`SearchFilesTool`).
  - Ciclo multi-step do `AgentLoop`, `maxIterations` e auto-compactação *mid-loop*.
  - `ContextCompactor` com `reasoning_effort: "none"` e proteção contra `Role::Tool` órfão.
  - Desacoplamento de sessão (`ChatSession` ↔ `ChatUiInterface`), TUI (`TerminalChatTest`) e persistência `.env` (`ConfigStoreTest`).

---

## 2. Nível 2 — Benchmarks Reais com LLM Local (Avaliação de Harness)

Usados para medir o impacto real de mudanças de harness (tools, system prompt, compactação, skills) sobre modelos locais no Ollama.

### Protocolo de execução justa
1. **Zero paralelismo na VRAM:** rode uma rodada por vez (modelos locais competem pela GPU/VRAM na RTX 5050 8 GB).
2. **Sessão limpa por rodada:** encerre o processo a cada rodada (`storage/logs/maurice.log` é truncado automaticamente a cada inicialização).
3. **Mínimo de 2–3 rodadas por cenário** para reduzir variância estocástica do modelo.
4. **Inspecione sempre o trace em `storage/logs/maurice.log`:** avalie não só a resposta final, mas quantas tools deram erro, se houve *premature stopping* ou *context poisoning*.

---

### Cenário A — Investigação Multi-Hop de Arquitetura (Stress Test Principal)

**Objetivo:** testar navegação em árvore (`list_files`), busca (`search_files`), leitura direcionada (`read_file`), encadeamento autônomo e retenção de fatos sem alucinar.

**Prompt:**
> Investigue este repositório PHP usando apenas ferramentas de leitura e responda de forma objetiva, citando os arquivos e métodos reais que você leu:
> 1. Fluxo ponta a ponta: trace o caminho exato de uma mensagem digitada pelo usuário desde o entrypoint em `bin/maurice` até a chamada HTTP para o Ollama e o retorno na tela (liste as classes/métodos na ordem de execução).
> 2. Desacoplamento da UI: qual interface separa a lógica de sessão da interface de terminal, e por que ela permite plugar uma UI Web depois?
> 3. Cálculo de auto-compactação: qual é a fórmula exata usada para calcular o limiar de auto-compactação, com quais valores padrão, e qual classe dispara a compactação?
> 4. Spinner no terminal: como o spinner consegue animar enquanto o PHP espera a resposta bloqueante do Guzzle, e o que impede que ele quebre ou crie processos filhos nos testes do PHPUnit?
> 5. Um ponto de melhoria real: aponte 1 limitação concreta que você encontrou no código atual (com arquivo e motivo).

**Gabarito objetivo (0 a 5 pontos):**
1. `bin/maurice` → `TerminalChat::start()` → `ChatSession::handleInput()` → `AgentLoop::run()` → `LoggingLlmClient::chat()` → `OpenAiCompatibleClient::chat()` → callbacks `onToken`/`onToolCall`/`onTurnComplete` na `ChatUiInterface`.
2. `Maurice\Ui\ChatUiInterface` (recebida por turno em `ChatSession::handleInput()`, permitindo plugar SSE/WebSocket sem duplicar comandos ou loop).
3. `floor(max(256, contextWindow - maxOutputTokens) * compactUsageRatio)` em `Config::compactThreshold()` (padrões `4096`, `1024`, `0.85` → `2611`), disparada por `AgentLoop` (mid-loop) e `ChatSession` (fim de turno) via `ContextCompactor::compact()`.
4. `Spinner` usa `pcntl_fork()` + `posix_kill(SIGTERM)`/`pcntl_waitpid`; nos testes (`php://memory`), `stream_isatty()` é `false`, mantendo `$animated = false` sem criar processos filhos.
5. Qualquer limitação verificada em arquivo real lido durante a rodada.

---

### Cenário B — Busca Cirúrgica por Símbolo (Eficiência de Tokens)

**Objetivo:** validar se o modelo usa `search_files` (grep) em vez de listar dezenas de pastas ou adivinhar caminhos.

**Prompt:**
> Sem adivinhar caminhos, descubra onde `MAURICE_MAX_ITERATIONS` é lida, qual é o valor mínimo permitido, e onde ela é injetada no loop agêntico. Cite arquivo e linha exata.

**Critério de aprovação:**
- Usa `search_files` com query `MAURICE_MAX_ITERATIONS` (ou `maxIterations`).
- 0 erros de tool.
- Cita `src/Config.php` (mínimo `1`, padrão `12`) e `bin/maurice`.

---

### Cenário C — Pressão de Contexto + Auto-Compactação Mid-Loop

**Objetivo:** garantir que investigações longas em janela de 4096 tokens compactam sem erro (`reasoning_effort: "none"`), sem gerar `Role::Tool` órfão e preservando fatos lidos no início.

**Prompt (2 turnos na mesma sessão):**
- **Turno 1:** *"Leia `src/Llm/OpenAiCompatibleClient.php`, `src/Cli/TerminalChat.php` e `src/Agent/ContextCompactor.php` e me diga em 3 bullets qual retry policy o cliente HTTP usa."*
- **Turno 2:** *"Agora liste todos os comandos `/` suportados pelo Maurice e diga onde cada um é tratado."*

**Critério de aprovação:**
- `CONTEXT.COMPACTED` aparece em `storage/logs/maurice.log` sem `Syntax error` e sem HTTP 400.
- No Turno 2, o modelo ainda responde corretamente sem perder o fio da conversa.

---

## 3. Placar de Avaliação & Baselines Registrados

| Critério | O que observar |
| :--- | :--- |
| **Acertos factuais (0–5)** | Fatos verificados em arquivos realmente lidos (sem alucinação) |
| **Precisão das tools** | Chamadas válidas vs erros (`Caminho não encontrado`, skill inexistente) |
| **Autonomia** | Encadeou até concluir ou parou cedo/pediu permissão? |
| **Eficiência de contexto** | Tokens de entrada no 1º turno e comportamento da compactação |
| **Latência total** | Tempo ponta a ponta na GPU local |

### Baseline inicial (2026-12-12 — Cenário A, 100% sequencial)
- **`qwen2.5:7b` — Maurice (pré-árvore/grep, 3 rodadas):** 1–3 tools OK, ~1/5 factual (parava cedo após `bin/maurice`).
- **`qwen2.5:7b` — OpenCode v2.5.1 (3 rodadas):** 0/5 nas 3 rodadas (prompt inicial de ~2.046 tokens confundiu o 7B; alucinou skills inexistentes em R1/R3 e despachou subagente órfão em R2).
- **`qwen3.5:9b` — OpenCode v2.5.1 (2 rodadas):** crash HTTP 400 nas 2 rodadas (prompt excedeu janela padrão de 4096 do Ollama).
- **`qwen3.5:9b` — Maurice pós-Degrau 13 (2 rodadas):** **10/10 tools certas / 0 erros** (navegação cirúrgica com `max_depth=3`), mas revelou estouro de 4096 tokens mid-loop e falha do `ContextCompactor` com *thinking* — ambos corrigidos no **Degrau 14**.
