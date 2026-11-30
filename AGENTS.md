# Diretrizes do Projeto — Maurice

O **Maurice** é um assistente pessoal em CLI construído do zero em **PHP 8.5 puro** (sem frameworks mágicos de IA) para dominar o **loop agêntico de IA moderna** com LLMs locais e praticar **POO/SOLID** e **testes HTTP determinísticos** na trilha de preparação para Backend PHP/Laravel Pleno.

## 1. Modo de trabalho (regra principal)
- **Construção interativa e incremental:** trabalhe **um degrau por vez**, sempre começando pelo mínimo necessário para o código rodar.
- **Abstrações sob demanda:** nunca despeje DTOs, interfaces, camadas ou padrões de uma vez só. Primeiro faça funcionar de forma simples; depois, quando a dor ficar visível, extraia a abstração explicando o *porquê* e o ganho concreto.
- **Ritmo guiado:** a cada interação, proponha apenas o próximo passo pequeno, explique o conceito envolvido e aguarde o retorno do usuário antes de avançar.
- **Para conduzir as sessões de desenvolvimento**, use a skill local em `.agents/skills/maurice-mentor/SKILL.md`.

## 2. Fonte da verdade da arquitetura
- Consulte sempre `.agents/ARCHITECTURE.md` como **fonte da verdade viva** da arquitetura alvo, da sequência de degraus e do estado atual do projeto.
- O documento de design inicial está em `docs/superpowers/specs/2026-11-24-maurice-v1-design.md`.
- Ao concluir cada degrau, atualize a seção **Progresso atual** em `.agents/ARCHITECTURE.md`.

## 3. Decisões técnicas fixas (v1)
- **Linguagem:** PHP 8.5 puro com Composer (PSR-4 `Maurice\\` → `src/`, `Maurice\\Tests\\` → `tests/`).
- **Dependências enxutas:** libs utilitárias de aplicação são bem-vindas (`guzzlehttp/guzzle`, `vlucas/phpdotenv`, `phpunit/phpunit`, etc.). **Proibido** adicionar SDKs ou frameworks de agente/IA (LangChain, Prism, Neuron AI, etc.) — o loop agêntico deve continuar em PHP puro.
- **Runtime local (v1):** Ollama falando o contrato padrão OpenAI **`POST /v1/chat/completions`** (mantendo compatibilidade futura para trocar por `llama-server` apenas alterando URL/modelo).
- **Hardware alvo:** RTX 5050 Laptop (8 GB VRAM) — priorizar modelos 7B–8B quantizados (ex.: `qwen2.5:7b`).
- **Testes:** toda a suíte PHPUnit deve rodar **100% offline e determinística** (usando fakes e `GuzzleHttp\Handler\MockHandler`), sem depender do Ollama ligado.

## 4. Próximos horizontes (não antecipar na v1)
- **v2:** *tool calling* real, *structured outputs* (JSON Schema), compactação de contexto e persistência de histórico.
- **Estudos paralelos/posteriores:** rodar o Maurice apontando para `llama-server` (`llama.cpp`) e reimplementar o projeto em **Python** como exercício.
