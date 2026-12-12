# Maurice

Assistente pessoal em CLI construído do zero em **PHP 8.5 puro** (sem frameworks ou SDKs de agente) para implementar na prática o **loop agêntico de IA moderna** rodando com LLMs locais via contrato padrão OpenAI (`POST /v1/chat/completions`).

## O que foi implementado

- **Loop Agêntico multi-step (`AgentLoop`):** ciclo completo `estado → LLM → tool_calls → execução segura → observação (role: tool) → condição de parada`, com limite de iterações (`maxIterations`) como *guardrail* e rollback de estado em caso de falha.
- **Streaming SSE (Server-Sent Events):** leitura incremental linha a linha (`data: {...}` até `[DONE]`) sobre HTTP com exibição token a token em tempo real e remontagem de `delta.tool_calls` fatiados.
- **Tool Calling com execução segura (`src/Tools/`):** contrato `ToolInterface` + `ToolRegistry` com `GetCurrentDatetimeTool`, `ListFilesTool` e `ReadFileTool` protegidas por `SafePath` (validação com `realpath()` bloqueando *path traversal* `../`, caminhos absolutos e symlinks fora do workspace, além de truncamento em 8 KB).
- **Structured Outputs & Compactação de Contexto (`ContextCompactor`):** suporte a `response_format` (`json_schema` estrito) para resumir históricos antigos preservando o `system` prompt e as mensagens mais recentes, acionado manualmente (`/compact`) ou automaticamente ao atingir 85% do orçamento de entrada da janela de contexto.
- **Observabilidade via Decorator (`src/Observability/`):** `LoggingLlmClient` + `TraceLogger` gravando cada requisição, payload completo (`in`), resposta (`out`), tokens, latência e execução de ferramentas em `storage/logs/maurice.log`.
- **Cliente HTTP desacoplado e resiliente:** `OpenAiCompatibleClient` atrás de `LlmClientInterface`, com retries apenas para falhas transitórias (timeout/rede/`5xx`), nunca para `4xx`. Compatível com **Ollama**, **`llama-server` (`llama.cpp`)**, **vLLM** ou qualquer API OpenAI-compatible trocando apenas variáveis de ambiente.
- **Testes 100% offline e determinísticos:** 49 testes PHPUnit (242 assertions) cobrindo domínio, ferramentas, compactação, sessão desacoplada, TUI, skills e integração HTTP com `GuzzleHttp\Handler\MockHandler` + `Middleware::history`, sem depender do Ollama ligado.

---

## Arquitetura

```text
bin/maurice                           # Entrypoint CLI (bootstrap e injeção de dependências)
src/
├── Config.php                        # DTO readonly (env + cálculo de orçamento de contexto)
├── Message/
│   ├── Role.php                      # Enum: System, User, Assistant, Tool
│   ├── Message.php                   # DTO readonly + serialização OpenAI
│   └── ToolCall.php                  # DTO readonly de chamada de ferramenta
├── Llm/
│   ├── Dto/
│   │   ├── ChatRequest.php           # Payload (messages, stream, tools, response_format, max_tokens)
│   │   ├── ChatResponse.php          # Resposta consolidada (message, usage, finishReason, latencyMs)
│   │   └── TokenUsage.php            # Contagem de tokens (in/out/total)
│   ├── LlmClientInterface.php        # Port (contrato HTTP agnóstico de provedor)
│   ├── OpenAiCompatibleClient.php    # Adapter Guzzle para POST /v1/chat/completions (JSON + SSE + retries)
│   └── LlmException.php              # Exceção de domínio
├── Tools/
│   ├── ToolInterface.php             # Contrato para ferramentas
│   ├── ToolRegistry.php              # Registro, schemas e captura controlada de erros
│   ├── SafePath.php                  # Proteção contra path traversal e caminhos absolutos
│   ├── GetCurrentDatetimeTool.php
│   ├── ListFilesTool.php
│   └── ReadFileTool.php
├── Agent/
│   ├── Conversation.php              # Histórico em memória + proteção do system prompt
│   ├── AgentLoop.php                 # Orquestrador do ciclo agêntico
│   └── ContextCompactor.php          # Compactação de histórico via JSON Schema
├── Observability/
│   ├── TraceLogger.php               # Log estruturado em storage/logs/maurice.log
│   └── LoggingLlmClient.php          # Decorator de LlmClientInterface
└── Cli/
    └── TerminalChat.php              # REPL interativo desacoplado de stdin/stdout/stderr
```

---

## Requisitos

- **PHP 8.5+** e **Composer**
- **Docker** (com NVIDIA Container Toolkit para aceleração GPU) — ou um servidor local compatível com `/v1/chat/completions` (Ollama nativo / `llama-server`)

## Como rodar

### 1. Instalar dependências e configurar ambiente
```bash
composer install
cp .env.example .env
```

### 2. Subir o Ollama local via Docker e baixar o modelo
```bash
docker compose up -d
docker compose exec ollama ollama pull qwen2.5:7b
```

### 3. Iniciar o Maurice
```bash
./bin/maurice
# ou com saída expandida das ferramentas:
./bin/maurice --verbose
```

Comandos disponíveis durante a conversa:
- `/history` — exibe o histórico atual da sessão (incluindo chamadas e retornos de ferramentas)
- `/compact` — compacta mensagens antigas usando *Structured Output*
- `/clear` — limpa o histórico preservando o `system` prompt
- `/config` — exibe ou altera variáveis do `.env` (`/config set <chave> <valor>`, `/config unset <chave>`)
- `/skills` — lista ou carrega uma skill sob demanda (`/skills <nome>`)
- `/tools` — lista todas as ferramentas executáveis registradas
- `/verbose` — alterna exibição compacta/expandida da saída das ferramentas
- `/help` — mostra a lista de comandos
- `/exit` — encerra a sessão

### 4. Acompanhar logs em tempo real (outro terminal)
```bash
tail -f storage/logs/maurice.log
```
*(O log é efêmero e truncado automaticamente a cada inicialização do Maurice, mantendo sempre apenas a sessão atual.)*

---

## Ambiente Sandbox (Isolamento)

O Maurice suporta **dois níveis de isolamento** para experimentar prompts, skills e ferramentas sem risco ao seu `$HOME` nem ao código do repositório:

### Nível 1 — Sandbox de Configuração e Workspace (padrão local)
- **Configuração isolada (`MAURICE_HOME`):** por padrão, o escopo "global" do Maurice aponta para `.maurice/home/` dentro do próprio repositório (`.maurice/home/AGENTS.md` e `.maurice/home/skills/`), **sem ler nem poluir `~/.maurice` ou `~/.agents`**. Para uso global em outros repos, basta definir `MAURICE_HOME=~/.maurice`.
- **Workspace isolado (`MAURICE_WORKSPACE`):** por padrão usa o diretório atual (`getcwd()`), mas pode ser apontado para a pasta `sandbox/` (protegida por `SafePath`):
  ```bash
  MAURICE_WORKSPACE=./sandbox ./bin/maurice
  ```

### Nível 2 — Sandbox de Processo/OS via Docker
Para isolamento completo de sistema operacional (especialmente útil ao testar futuras ferramentas de escrita/shell), use o perfil `sandbox` do `docker-compose.yml`:

```bash
docker compose up -d ollama
docker compose --profile sandbox run --rm maurice-sandbox
```

Como o container é isolado:
- O código do Maurice é montado em `/app:ro` (**somente leitura** — impossível sobrescrever o próprio código ou `.git`).
- Apenas `./sandbox` é montado com escrita em `/workspace:rw` (`MAURICE_WORKSPACE=/workspace`).
- O container fala direto com o `ollama` pela rede interna do Docker (`http://ollama:11434/v1/`), sem acesso ao seu `$HOME` ou chaves SSH.

---

## Configuração via variáveis de ambiente

| Variável | Padrão | Descrição |
| --- | --- | --- |
| `MAURICE_BASE_URL` | `http://127.0.0.1:11434/v1/` | URL base da API OpenAI-compatible (Ollama, `llama-server`, etc.) |
| `MAURICE_MODEL` | `qwen2.5:7b` | Modelo usado nas requisições |
| `MAURICE_TIMEOUT` | `120` | Timeout HTTP em segundos |
| `MAURICE_MAX_RETRIES` | `2` | Retries para falhas transitórias (rede/timeout/`5xx`) |
| `MAURICE_CONTEXT_WINDOW` | `4096` | Tamanho da janela de contexto para cálculo de auto-compactação |
| `MAURICE_MAX_OUTPUT_TOKENS` | `1024` | Orçamento reservado para resposta na fórmula de auto-compactação |
| `MAURICE_MAX_ITERATIONS` | `12` | Limite máximo de iterações do `AgentLoop` por turno |
| `MAURICE_HOME` | `.maurice/home` | Diretório "global" controlado do Maurice (`AGENTS.md` + `skills/`) |
| `MAURICE_WORKSPACE` | *(diretório atual)* | Diretório raiz permitido para as ferramentas (`SafePath`) |
| `MAURICE_SYSTEM_PROMPT` | *(prompt padrão em PT-BR)* | Instrução de sistema inicial (opcional) |

**Regra da auto-compactação:** ao final de cada turno, se `prompt_tokens` atingir `floor((MAURICE_CONTEXT_WINDOW - MAURICE_MAX_OUTPUT_TOKENS) * 0.85)` (com os defaults `4096` e `1024`, o gatilho fica em `2611` tokens), o `ContextCompactor` resume as mensagens antigas via *Structured Output* (`max_tokens = 512`) preservando o `system` prompt e as 4 mensagens mais recentes. Históricos com 4 ou menos mensagens (sem contar o `system`) não são compactados.

Exemplo apontando para um `llama-server` local:
```bash
MAURICE_BASE_URL=http://127.0.0.1:8080/v1 MAURICE_MODEL=local-model ./bin/maurice
```

---

## Testes

Toda a suíte roda **100% offline** (sem precisar do Docker ou Ollama ligados):

```bash
./vendor/bin/phpunit --testdox
```

---

## Limitações conhecidas

- **Compactação com perdas (*lossy*) e uso em contextos curtos:** o `ContextCompactor` resume o histórico antigo com teto de `512` tokens (`max_tokens`), o que implica perda de detalhes exatos das mensagens originais. Acionar `/compact` manualmente em conversas curtas também adiciona uma chamada extra à LLM com pouco ganho prático de tokens.
- **Auto-compactação checada apenas ao fim do turno:** a verificação contra `compactThreshold()` roda após o retorno do `AgentLoop`, não entre iterações internas do `for`. Em um turno com várias leituras grandes de arquivo, a janela padrão de `4096` tokens do Ollama pode ser pressionada antes da compactação disparar.
- **Execução síncrona de múltiplas ferramentas:** quando a LLM retorna várias `tool_calls` na mesma iteração, o loop executa cada uma em sequência (`foreach`). Para ferramentas locais de disco o impacto é desprezível, mas para futuras ferramentas de I/O de rede lento exigiria execução concorrente (ex.: `GuzzleHttp\Promise` ou coroutines).
- **Autonomia conservadora em modelos 7B:** modelos compactos como `qwen2.5:7b` às vezes pausam pedindo confirmação verbal ao usuário antes de abrir arquivos, em vez de encadear ferramentas somente leitura até concluir a investigação.
- **Histórico apenas em memória:** ao encerrar o CLI (`/exit`), a conversa atual não é persistida em disco.
- **Granularidade de retries nos logs:** como a observabilidade foi implementada via *Decorator* (`LoggingLlmClient`), os logs registram cada chamada completa ao cliente HTTP, mas não detalham individualmente cada tentativa interna de retry executada dentro do `OpenAiCompatibleClient`.
- **Modelos *thinking* (`delta.reasoning`):** o parser SSE em `OpenAiCompatibleClient` consome apenas `delta.content` e `delta.tool_calls`. Modelos com raciocínio interno (como `qwen3.5:9b`) emitem tokens de pensamento em `delta.reasoning`, que atualmente são descartados (podendo resultar em resposta vazia na tela caso o modelo emita apenas raciocínio em uma iteração).

---

## Próximos passos (roadmap)

- **Permissões de ferramentas:** camada de aprovação interativa (`once`, `session`, `always`, `yolo`)
- **Autonomia do loop:** política para encadear ferramentas somente leitura sem pedir confirmação verbal a cada passo
- **UX do terminal:** alternância de verbosidade (`/verbose`) para ocultar saídas brutas de ferramentas no chat
- **Persistência de sessões:** salvar e retomar conversas em disco (JSON/SQLite)
