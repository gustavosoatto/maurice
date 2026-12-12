<?php

declare(strict_types=1);

namespace Maurice\Tests\Unit;

use InvalidArgumentException;
use Maurice\Agent\AgentLoop;
use Maurice\Agent\ChatSession;
use Maurice\Agent\Conversation;
use Maurice\Config;
use Maurice\Llm\Dto\ChatRequest;
use Maurice\Llm\Dto\ChatResponse;
use Maurice\Llm\LlmClientInterface;
use Maurice\Message\ToolCall;
use Maurice\Prompt\PromptAssembler;
use Maurice\Skills\LoadSkillTool;
use Maurice\Skills\SkillRegistry;
use Maurice\Ui\ChatUiInterface;
use PHPUnit\Framework\TestCase;

final class PromptAndSkillsTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/maurice-skills-' . uniqid('', true);
        mkdir($this->tempDir . '/global/skills/php-debug', 0775, true);
        mkdir($this->tempDir . '/global/skills/shared', 0775, true);
        mkdir($this->tempDir . '/project/skills/shared', 0775, true);

        file_put_contents($this->tempDir . '/global/AGENTS.md', 'Prefira respostas curtas.');
        file_put_contents($this->tempDir . '/project/AGENTS.md', 'Use PHP 8.5 puro.');

        file_put_contents(
            $this->tempDir . '/global/skills/php-debug/SKILL.md',
            "---\nname: php-debug\ndescription: Diagnostica erros PHPUnit.\n---\n\n# Debug PHP\nPasso 1: rode phpunit.",
        );
        file_put_contents(
            $this->tempDir . '/global/skills/shared/SKILL.md',
            "---\nname: shared\ndescription: Versão global.\n---\n\nCorpo global.",
        );
        file_put_contents(
            $this->tempDir . '/project/skills/shared/SKILL.md',
            "---\nname: shared\ndescription: Versão do projeto.\n---\n\nCorpo do projeto.",
        );
    }

    protected function tearDown(): void
    {
        $files = [
            '/global/skills/php-debug/SKILL.md',
            '/global/skills/shared/SKILL.md',
            '/project/skills/shared/SKILL.md',
            '/global/AGENTS.md',
            '/project/AGENTS.md',
        ];
        foreach ($files as $f) {
            @unlink($this->tempDir . $f);
        }
        foreach ([
            '/global/skills/php-debug',
            '/global/skills/shared',
            '/global/skills',
            '/global',
            '/project/skills/shared',
            '/project/skills',
            '/project',
            '',
        ] as $d) {
            @rmdir($this->tempDir . $d);
        }
    }

    public function testSkillRegistryDiscoversOverridesAndLazyLoadsBodyWithoutFrontmatter(): void
    {
        $registry = new SkillRegistry([
            'system' => $this->tempDir . '/global/skills',
            'project' => $this->tempDir . '/project/skills',
        ]);

        self::assertFalse($registry->isEmpty());
        self::assertCount(2, $registry->all());
        self::assertTrue($registry->has('php-debug'));
        self::assertTrue($registry->has('shared'));

        $byName = [];
        foreach ($registry->all() as $skill) {
            $byName[$skill->name] = $skill;
        }
        self::assertSame('system', $byName['php-debug']->scope);
        self::assertSame('project', $byName['shared']->scope);

        // Projeto sobrescreve global quando o nome coincide
        self::assertSame('Corpo do projeto.', $registry->load('shared'));
        self::assertSame("# Debug PHP\nPasso 1: rode phpunit.", $registry->load('php-debug'));

        $catalog = $registry->renderCatalog();
        self::assertStringContainsString('- php-debug: Diagnostica erros PHPUnit.', $catalog);
        self::assertStringContainsString('- shared: Versão do projeto.', $catalog);
        self::assertStringNotContainsString('Passo 1: rode phpunit.', $catalog);
    }

    public function testPromptAssemblerLayersBaseGlobalProjectAndSkillCatalog(): void
    {
        $registry = new SkillRegistry([$this->tempDir . '/global/skills']);

        $prompt = (new PromptAssembler(
            basePrompt: 'Base do Maurice.',
            globalAgentsFile: $this->tempDir . '/global/AGENTS.md',
            projectAgentsFile: $this->tempDir . '/project/AGENTS.md',
            skills: $registry,
        ))->assemble();

        self::assertStringContainsString('Base do Maurice.', $prompt);
        self::assertStringContainsString("## Instruções globais\nPrefira respostas curtas.", $prompt);
        self::assertStringContainsString("## Instruções do projeto\nUse PHP 8.5 puro.", $prompt);
        self::assertStringContainsString('- php-debug: Diagnostica erros PHPUnit.', $prompt);
        self::assertStringNotContainsString('Passo 1: rode phpunit.', $prompt);
    }

    public function testLoadSkillToolLoadsSkillAndThrowsOnUnknownName(): void
    {
        $registry = new SkillRegistry([$this->tempDir . '/global/skills']);
        $tool = new LoadSkillTool($registry);

        self::assertSame("# Debug PHP\nPasso 1: rode phpunit.", $tool->execute(['name' => 'php-debug']));

        try {
            $tool->execute(['name' => 'inexistente']);
            self::fail('Era esperado lançar InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Skill desconhecida', $e->getMessage());
        }
    }

    public function testChatSessionHandlesSlashSkillListAndDeterministicLoad(): void
    {
        $registry = new SkillRegistry([
            'system' => $this->tempDir . '/global/skills',
            'project' => $this->tempDir . '/project/skills',
        ]);
        $config = new Config();
        $conversation = new Conversation($config->systemPrompt);
        $dummyLlm = new class implements LlmClientInterface {
            public function chat(ChatRequest $request, ?callable $onToken = null): ChatResponse
            {
                throw new \RuntimeException('Não deveria chamar LLM');
            }
        };

        $session = new ChatSession(
            $config,
            $conversation,
            new AgentLoop($dummyLlm, $conversation, $config->model),
            skills: $registry,
        );

        $events = [];
        $ui = new class ($events) implements ChatUiInterface {
            /** @param list<array{0: string, 1: string}> $events */
            public function __construct(public array &$events) {}
            public function onAssistantStart(): void {}
            public function onToken(string $token): void {}
            public function onToolCall(ToolCall $call, string $result): void {}
            public function onTurnComplete(ChatResponse $response): void {}
            public function onHistory(array $messages): void {}
            public function onInfo(string $message): void { $this->events[] = ['info', $message]; }
            public function onError(string $message): void { $this->events[] = ['error', $message]; }
        };

        self::assertTrue($session->handleInput('/skill', $ui));
        self::assertSame('info', $events[0][0]);
        self::assertStringContainsString('php-debug [sistema]', $events[0][1]);
        self::assertStringContainsString('shared [projeto]', $events[0][1]);

        self::assertTrue($session->handleInput('/skill php-debug', $ui));
        self::assertSame('info', $events[1][0]);
        self::assertStringContainsString("Skill 'php-debug' carregada", $events[1][1]);
        self::assertCount(2, $conversation->messages());
        self::assertStringContainsString('Passo 1: rode phpunit.', $conversation->messages()[1]->content);
    }
}
