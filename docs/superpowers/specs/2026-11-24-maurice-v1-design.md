# Maurice v1 — Design Doc (Chatbot Local & Fundação do Loop Agêntico)

**Data:** 2026-11-24  
**Projeto:** Maurice (`/home/gusoatto/Work/maurice`)  
**Objetivo:** Construir a primeira versão do assistente pessoal **Maurice** em CLI usando uma LLM rodando localmente, sem frameworks mágicos, como laboratório prático para dominar o loop agêntico de IA moderna e reforçar POO/SOLID e testes HTTP determinísticos (trilha de entrevistas Backend PHP/Laravel Pleno).

---

## 1. Intenção e Porquê

- **Aprender por dentro:** sair apenas do uso de ferramentas prontas (Claude Code, Antigravity) e implementar em código o ciclo completo de uma aplicação com LLM (`estado → chamada HTTP → streaming/observação → condição de parada`).
- **Alinhamento de carreira:** treinar na prática POO, SOLID, DTOs tipados (`readonly` + `enum`), inversão de dependência e testes HTTP determinísticos em PHP 8.5 (mesmo princípio do `Http::fake()` do Laravel).
- **Portabilidade futura:** manter o contrato HTTP padronizado (`/v1/chat/completions`) e as responsabilidades bem separadas para:
  1. Trocar Ollama por `llama-server` (`llama.cpp`) em estudo posterior sem reescrever o loop.
  2. Reimplementar o mesmo projeto em **Python** como exercício depois de pronto em PHP.

---

## 2. Escopo da v1

### Goals (o que a v1 entrega)
- **Setup do Ollama local** rodando na RTX 5050 Laptop (8 GB VRAM) com modelo adequado (ex.: `qwen2.5:7b`, que cabe folgado em 8 GB e já tem bom suporte a *tool calling* para a v2).
- **CLI interativa (`php bin/maurice`)** para conversar com o Maurice no terminal, com:
  - *Streaming* token a token em tempo real.
  - Comandos locais: `/clear` (zera histórico), `/history` (exibe mensagens da sessão), `/exit` (encerra).
  - Resumo discreto ao final de cada turno (latência e uso de tokens quando retornado pelo servidor).
- **Arquitetura POO/SOLID limpa**, já desenhada com os encaixes para *tool calling* na v2:
  - DTOs imutáveis (`readonly class` + `enum`).
  - Contrato `LlmClientInterface` desacoplado do cliente HTTP concreto.
  - `OpenAiCompatibleClient` usando Guzzle falando `POST /v1/chat/completions` (streaming SSE + tratamento de erro HTTP/timeout + retry simples para falhas transitórias).
  - `Conversation` gerenciando *system prompt* e histórico da sessão em memória.
  - `AgentLoop` estruturado com `maxIterations` e condição de parada (na v1 executa 1 iteração por turno do usuário, pronto para o ciclo multi-step de *tools* na v2).
- **Testes automatizados determinísticos (PHPUnit):**
  - Testes unitários para DTOs, `Conversation` e `AgentLoop` (com fake de `LlmClientInterface`).
  - Testes HTTP determinísticos do `OpenAiCompatibleClient` usando `GuzzleHttp\Handler\MockHandler` cobrindo sucesso (`200` com SSE), erro (`500`), timeout e payload enviado — rodando 100% offline, sem Ollama ligado.

### Non-goals (fica para próximas fases)
- *Tool calling* real (executar comandos, ler/escrever arquivos, buscar web) — **v2**.
- *Structured outputs* com JSON Schema e compactação automática de contexto — **v2**.
- Persistência de conversas em disco/banco (SQLite/JSON) — **v2** (na v1 o histórico vive apenas na memória da sessão).
- Interface web/TUI avançada.
- Setup de `llama-server` (`llama.cpp`) e port para Python — **estudos posteriores** após a v1 rodando no Ollama.

### Anti-goals (o que tornaria o projeto um fracasso mesmo funcionando)
- Usar SDK ou framework de agente mágico (LangChain, Prism, Neuron AI, etc.) que esconda o protocolo HTTP/SSE e o loop.
- Misturar lógica de terminal (`echo`/`fgets`), serialização JSON e estado da conversa no mesmo arquivo/classe.
- Depender do Ollama ligado para rodar a suíte de testes.

---

## 3. Restrições

- **Hardware local:** NVIDIA GeForce RTX 5050 Laptop GPU (8 GB VRAM) e 15 GiB RAM. Modelos escolhidos devem caber com folga em 8 GB VRAM (7B–8B quantizados Q4) deixando espaço para janela de contexto.
- **Ambiente:** Linux, PHP 8.5.12 + Composer 2.10.3 já instalados; Ollama precisa ser instalado/iniciado no setup.
- **Dependências enxutas:** apenas `guzzlehttp/guzzle` (runtime) e `phpunit/phpunit` (dev), mantendo o foco na implementação manual do protocolo e do loop.

---

## 4. Abordagens Consideradas

### 4.1 Linguagem
- **PHP 8.5 puro *(escolhida)*:** reforça diretamente POO/SOLID, DTOs tipados e testes HTTP para a trilha de entrevistas Backend PHP/Laravel Pleno; protocolo HTTP é idêntico ao de outras linguagens. *Trade-off:* ecossistema de IA menor (o que aqui ajuda a não depender de abstrações prontas).
- **Node 26 (TypeScript):** ótimo streaming nativo e tipagem para schemas, mas descola do foco principal em PHP/Laravel.
- **Python 3.14:** padrão da área de IA e sintaxe enxuta, mas também descola do foco em PHP/Laravel. **Decisão:** fica como exercício de reimplementação após a v1 em PHP ficar pronta.

### 4.2 Runtime de LLM local
- **Ollama via `/v1/chat/completions` *(escolhida para v1)*:** setup rápido, já familiar ao Gustavo, gerencia download/VRAM automaticamente e fala o contrato OpenAI padrão. *Trade-off:* esconde ajustes finos de inferência e limita `num_ctx` por padrão (mitigado documentando/configurando o modelo).
- **`llama.cpp` (`llama-server`):** controle total de `.gguf`, VRAM, contexto e KV cache, mas maior atrito inicial. **Decisão:** fica como estudo dedicado logo após o Maurice rodar com Ollama — sem precisar mudar o loop graças à `LlmClientInterface`.
- **vLLM:** voltado a produção/alta concorrência; pesado demais para uso pessoal em 8 GB VRAM.

### 4.3 Camada HTTP e Testes
- **Guzzle + PHPUnit *(escolhida)*:** mesmo motor por baixo do `Http::fake()` do Laravel; `MockHandler` permite testar cenários `200`/SSE, `500` e timeout de forma limpa e determinística.
- **`curl` nativo do PHP + PHPUnit:** zero dependências externas, mas parsing manual de streaming cURL + mocks nos testes acrescentam ruído fora do objetivo principal.

---

## 5. Arquitetura e Componentes

```text
bin/maurice                  # Entrypoint CLI (REPL, comandos /clear /history /exit, output streaming)
src/
├── Config.php               # DTO readonly com baseUrl, model, timeout, maxRetries, systemPrompt (lê env com defaults)
├── Message/
│   ├── Role.php             # Enum: System, User, Assistant
│   └── Message.php          # DTO readonly: role, content
├── Llm/
│   ├── ChatRequest.php      # DTO readonly: model, messages, stream, temperature
│   ├── ChatResponse.php     # DTO readonly: message, usage, finishReason, latencyMs
│   ├── TokenUsage.php       # DTO readonly: promptTokens, completionTokens, totalTokens
│   ├── LlmException.php     # Exceção de domínio para erros de rede/HTTP/parse
│   ├── LlmClientInterface.php
│   └── OpenAiCompatibleClient.php  # Implementação Guzzle p/ POST /v1/chat/completions (SSE + retry)
├── Agent/
│   ├── Conversation.php     # Histórico em memória + system prompt
│   └── AgentLoop.php        # Orquestrador: estado → LLM → observação → parada (com maxIterations)
└── Cli/
    └── TerminalChat.php     # Loop interativo desacoplado de stdin/stdout para facilitar manutenção
tests/
├── Unit/
│   ├── MessageTest.php
│   ├── ConversationTest.php
│   └── AgentLoopTest.php
└── Integration/
    └── OpenAiCompatibleClientTest.php  # Guzzle MockHandler: 200 SSE, 500, timeout, retries, payload
```

### Contratos principais (escolhas de design)
- **`LlmClientInterface::chat(ChatRequest $request, ?callable $onToken = null): ChatResponse`**
  - Quando `$onToken` é fornecido e `$request->stream === true`, o cliente lê a resposta SSE linha a linha (`data: {...}` até `data: [DONE]`), dispara `$onToken(string $delta)` em tempo real e retorna o `ChatResponse` consolidado ao final.
- **Retries seguros:** `OpenAiCompatibleClient` tenta novamente apenas em falhas transitórias (erro de conexão/timeout ou HTTP `5xx`), até `maxRetries` (padrão `2`), nunca em `4xx` (erro de payload/modelo inexistente).
- **Configuração via variáveis de ambiente (com defaults sensatos para Ollama local):**
  - `MAURICE_BASE_URL=http://127.0.0.1:11434/v1`
  - `MAURICE_MODEL=qwen2.5:7b`
  - `MAURICE_TIMEOUT=120`
  - `MAURICE_SYSTEM_PROMPT=...`
  - (Para testar `llama-server` no futuro, bastará trocar `MAURICE_BASE_URL` e `MAURICE_MODEL`.)

---

## 6. Decisões deixadas para o plano de implementação

- Detalhes de formatação visual do terminal (cores ANSI simples e prompt do usuário/assistente).
- Estrutura exata do `composer.json` (PSR-4 `Maurice\\` → `src/`, `Maurice\\Tests\\` → `tests/`) e `phpunit.xml`.
- Script/instruções de instalação e verificação do Ollama + `ollama pull qwen2.5:7b`.
