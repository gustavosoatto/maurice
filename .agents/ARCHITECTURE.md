# Arquitetura & Mapa Incremental — Maurice

Este arquivo é a **fonte da verdade viva** da arquitetura alvo do Maurice e da ordem de construção degrau por degrau.

---

## 1. Progresso atual

- **Degrau atual:** `Degrau 15 concluído — próximos itens: Permissões/Guardrails de Tools, Persistência SQLite ou Swoole para tools assíncronas`
- **Concluídos (v1 + v2):**
  - `Degrau 0 — Infra local & protocolo cru` (Ollama em Docker com RTX 5050 `100% GPU`, `qwen2.5:7b` respondendo em `/v1/chat/completions`).
  - `Degrau 1 — Mínimo que roda em PHP` (`git init`, `composer.json`, `guzzlehttp/guzzle` e `bin/maurice` mínimo respondendo no terminal).
  - `Degrau 2 — Conversa contínua no terminal (REPL)` (`while (true)`, `system` prompt, histórico em array `$messages`, comandos `/history`, `/clear`, `/exit` e rollback com `array_pop` em caso de erro).
  - `Degrau 3 — Primeiras abstrações (DTOs + Conversation + PHPUnit)` (`Role` enum, `Message` readonly DTO, `Conversation`, `phpunit/phpunit` 13.4 + `MessageTest` e `ConversationTest` passando 100% offline).
  - `Degrau 4 — Desacoplamento HTTP + Testes determinísticos` (`Config`, `ChatRequest`, `ChatResponse`, `TokenUsage`, `LlmException`, `LlmClientInterface`, `OpenAiCompatibleClient` com retries seguros + `OpenAiCompatibleClientTest` usando `MockHandler` e `Middleware::history`).
  - `Degrau 5 — Streaming SSE + AgentLoop + TerminalChat` (streaming SSE linha a linha com `stream_options.include_usage`, `AgentLoop` com `maxIterations` e `shouldStop`, `TerminalChat` desacoplado de stdin/stdout, `bin/maurice` enxuto e `AgentLoopTest` + teste SSE no `MockHandler`).

---

## 2. Arquitetura alvo da v1 (onde queremos chegar)

```text
bin/maurice                  # Entrypoint CLI (REPL, comandos /clear /history /exit, output streaming)
src/
├── Config.php               # DTO readonly com baseUrl, model, timeout, maxRetries, systemPrompt
├── Message/
│   ├── Role.php             # Enum: System, User, Assistant
│   └── Message.php          # DTO readonly: role, content
├── Llm/
│   ├── Dto/
│   │   ├── ChatRequest.php  # DTO readonly: model, messages, stream, temperature
│   │   ├── ChatResponse.php # DTO readonly: message, usage, finishReason, latencyMs
│   │   └── TokenUsage.php   # DTO readonly: promptTokens, completionTokens, totalTokens
│   ├── LlmException.php     # Exceção de domínio (rede, HTTP, parse)
│   ├── LlmClientInterface.php
│   └── OpenAiCompatibleClient.php  # Guzzle p/ POST /v1/chat/completions (SSE + retry)
├── Agent/
│   ├── Conversation.php     # Histórico em memória + system prompt
│   └── AgentLoop.php        # Orquestrador: estado → LLM → observação → parada (com maxIterations)
└── Cli/
    └── TerminalChat.php     # Loop interativo desacoplado de stdin/stdout
tests/
├── Unit/
│   ├── MessageTest.php
│   ├── ConversationTest.php
│   └── AgentLoopTest.php
└── Integration/
    └── OpenAiCompatibleClientTest.php  # Guzzle MockHandler: 200 SSE, 500, timeout, retries
```

### Contratos-chave da arquitetura alvo
- **Endpoint:** `POST /v1/chat/completions` (compatível com Ollama, `llama-server` e APIs OpenAI).
- **Configuração via env (com defaults para Ollama local):**
  - `MAURICE_BASE_URL=http://127.0.0.1:11434/v1`
  - `MAURICE_MODEL=qwen2.5:7b`
  - `MAURICE_TIMEOUT=120`
  - `MAURICE_SYSTEM_PROMPT=...`
- **Retries seguros:** até 2 tentativas apenas para falhas transitórias (timeout/rede/`5xx`), nunca para `4xx`.

---

## 3. Trilha de degraus (construção interativa)

Cada degrau entrega algo executável e ensina um conceito antes de introduzir a próxima abstração:

- [x] **Degrau 0 — Infra local & protocolo cru:** Instalar/subir Ollama, baixar `qwen2.5:7b` e fazer 1 chamada `curl` para `http://127.0.0.1:11434/v1/chat/completions` para enxergar o JSON de ida e volta antes de escrever PHP.
- [x] **Degrau 1 — Mínimo que roda em PHP:** Inicializar Git + `composer.json` + instalar `guzzlehttp/guzzle` e criar `bin/maurice` enviando 1 mensagem fixa/digitada e imprimindo a resposta.
- [x] **Degrau 2 — Conversa contínua no terminal (REPL):** Adicionar loop interativo com histórico em `array`, *system prompt* e comandos `/clear`, `/history`, `/exit`. *(Aqui sentimos na pele o limite de arrays soltos e script único.)*
- [x] **Degrau 3 — Primeiras abstrações (DTOs + `Conversation`):** Extrair `Role` (enum), `Message` (DTO `readonly`) e `Conversation` + instalar `phpunit/phpunit` e escrever os primeiros testes unitários.
- [x] **Degrau 4 — Desacoplamento HTTP + Testes determinísticos:** Extrair `LlmClientInterface`, `OpenAiCompatibleClient`, DTOs `ChatRequest`/`ChatResponse`/`TokenUsage`/`LlmException`/`Config`, retries e testes com `GuzzleHttp\Handler\MockHandler` (`200`, `500`, timeout, payload).
- [x] **Degrau 5 — Streaming SSE + `AgentLoop`:** Implementar leitura SSE token a token (`data: {...}` até `[DONE]`), extrair `AgentLoop` (com `maxIterations` e condição de parada) e `TerminalChat`, exibindo latência e tokens por turno.

---

## 4. Trilha da v2 (construção interativa)

- [x] **Degrau 6 — Protocolo cru de *Tool Calling* + 1ª ferramenta (`get_current_datetime`):** Testar `"tools"` via `curl` cru, adicionar `Role::Tool`, `ToolCall` DTO e fechar o ciclo multi-step real no `AgentLoop` (`LLM → tool_calls → execução → role: tool → LLM → stop`) com testes determinísticos.
- [x] **Degrau 7 — `ToolInterface` + `ToolRegistry` + ferramentas seguras de arquivo:** Extrair contrato de ferramentas, adicionar `list_files` / `read_file` com proteção contra *path traversal* (`../`) e validação de argumentos.
- [x] **Degrau 8 — Observabilidade (`src/Observability/`):** `TraceLogger` gravando em `storage/logs/maurice.log` + `LoggingLlmClient` (*Decorator* de `LlmClientInterface`) registrando cada evento do loop (`conversation.user_appended`, `agent.iteration_start`, `llm.request` com payload/tools, `llm.response`, `tool.executed`, `llm.error`).
- [x] **Degrau 9 — *Structured Outputs* (JSON Schema) + Compactação de contexto:** Suporte a `response_format` (`json_schema`) em `ChatRequest`, `ContextCompactor` resumindo histórico antigo via JSON Schema estruturado, comando `/compact` e auto-compactação ao atingir limiar de tokens.

## 5. Trilha pós-v2 (UI Desacoplada, Segurança, Autonomia e Concorrência)

- [x] **Degrau 10 — Desacoplar Sessão da UI (`ChatSession` + `ChatUiInterface`):** Extrair comandos (`/clear`, `/compact`, `/history`, `/exit`), disparo do `AgentLoop` e auto-compactação para `src/Agent/ChatSession.php` falando apenas com `src/Ui/ChatUiInterface.php`, deixando `TerminalChat` puramente como driver de I/O/apresentação (pronto para trocar por TUI rica ou Web/SSE depois).
- [x] **Degrau 11 — TUI ANSI rica (estilo CLI moderna):** Nova tela de terminal plugada em `ChatUiInterface` (`src/Cli/Ansi.php` + `src/Cli/TerminalChat.php`) com banner/header (modelo, workspace, uso de contexto), cores ANSI (com detecção de TTY/`NO_COLOR`), blocos limpos para usuário/assistente/tools, barra visual de uso de contexto, `/help` e modo `/verbose` (`--verbose`/`-v`) colapsando a saída crua das tools por padrão.
- [x] **Degrau 12 — Autonomia do loop + Ergonomia das tools:** `ListFilesTool` retornando caminhos relativos completos ao workspace (`src/Cli/`, `src/Config.php`), `maxIterations` configurável via `MAURICE_MAX_ITERATIONS` (default `12`), `systemPrompt` focado em investigação autônoma com evidência real e log efêmero truncado a cada inicialização (`TraceLogger::$truncate`).
- [x] **Degrau 13 — Exploração em árvore + busca grep (`list_files` recursivo com teto `N+` + `search_files`):** `ListFilesTool` com `max_depth` (1..4, padrão 2) sinalizando explicitamente `[profundidade: N+]` e `(...)` quando há subníveis não expandidos + `[truncado em M+ itens]`; nova `SearchFilesTool` (`search_files`) retornando `caminho:linha: trecho` com indicador `[30+ ocorrências]`.
- [x] **Degrau 14 — Compactação robusta (*thinking models* + mid-loop):** `ChatRequest::$reasoningEffort` (`reasoning_effort: "none"` na compactação para modelos *thinking* como `qwen3.5:9b`), proteção contra `Role::Tool` órfão no corte de `ContextCompactor`, truncamento seguro do transcript e auto-compactação entre iterações do `AgentLoop`.
- [x] **Degrau 15 — Prompt em camadas (`AGENTS.md`) + Skills sob demanda (`SKILL.md`) + Sandbox:** `MAURICE_HOME` (padrão `.maurice/home` dentro do repo, sem tocar em `~/.maurice`), `MAURICE_WORKSPACE`, `PromptAssembler` + `SkillRegistry` + `LoadSkillTool` + `/skills [nome]` + `/tools`, e sandbox Docker (`Dockerfile.sandbox` + profile `sandbox` no `docker-compose.yml` montando `/app:ro` e `./sandbox:/workspace:rw`).
- [ ] **Permissões / Guardrails de Tools (Segurança):** Camada de aprovação por ferramenta antes da execução, com níveis `once` (só dessa vez), `session` (toda esta sessão), `always` (persistido) e modo `yolo` (libera tudo).
- [ ] **Execução assíncrona de tools com Swoole (Concorrência):** Extrair a execução de múltiplos `tool_calls` retornados em um mesmo turno para um executor concorrente usando coroutines do Swoole (com fallback síncrono/testável offline), reduzindo a latência quando o LLM dispara várias ferramentas em paralelo.

## 6. Estudos futuros (fora da v2)

- **Estudo `llama-server`:** subir um `.gguf` direto no `llama.cpp` e aprofundar em tokenizer, KV cache, quantização e flags de inferência apontando o Maurice via `MAURICE_BASE_URL`.
- **Estudo Python:** reimplementar a mesma arquitetura em Python 3.14 como exercício comparativo.
