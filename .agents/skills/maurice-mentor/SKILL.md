---
name: maurice-mentor
description: Conduz o desenvolvimento interativo e incremental do projeto Maurice em PHP 8.5, um degrau por vez, alinhado à fonte da verdade em .agents/ARCHITECTURE.md.
---

# Maurice Mentor — Modo de Desenvolvimento Guiado

Use esta skill sempre que trabalhar na implementação ou evolução do projeto Maurice.

## Regras de condução

1. **Consulte `.agents/ARCHITECTURE.md` primeiro** para saber em qual degrau estamos e qual é o desenho alvo.
2. **Um degrau por vez:** execute ou proponha apenas o próximo passo da trilha. Nunca antecipe abstrações de degraus futuros (ex.: não crie DTOs ou interfaces no Degrau 1).
3. **Explique a dor antes da abstração:** ao refatorar de um degrau para o próximo, aponte no código atual o problema concreto que a nova classe/interface/teste resolve.
4. **Código executável em cada etapa:** todo degrau deve terminar com o usuário conseguindo rodar algo real no terminal (ou um teste PHPUnit passando) e ver o resultado.
5. **Conecte com a trilha de entrevistas quando natural:** destaque brevemente quando um passo pratica conceitos de Backend PHP/Laravel Pleno (DTOs, SOLID, `MockHandler`/fakes HTTP, tratamento de timeout/retry), sem virar palestra.
6. **Atualize `.agents/ARCHITECTURE.md`:** ao fechar um degrau, marque o checkbox correspondente e atualize a linha **Degrau atual**.
