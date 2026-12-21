<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Skill;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Skills\SkillViewTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Skill\ImportedSkill;
use OpenCCK\App\Skill\SkillLibrary;
use OpenCCK\App\Skill\SkillLint;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemorySkillUsageRepository;

/**
 * spec: brief/skills-mcp.md#постепенное-раскрытие-у-всех-скиллов — advice at saving, the budget of the index, the
 *       same text not given twice in a run
 */
final class SkillDisclosureTest extends AsyncTestCase {
    /** @param array<string, string> $files */
    private static function bundle(string $description, string $body, array $files = []): ImportedSkill {
        return ImportedSkill::fromFiles(['SKILL.md' => "---\nname: lint\ndescription: {$description}\n---\n\n{$body}"] + $files, 'agent', '');
    }

    public function testTheAdviceNamesWhatMakesASkillWorkWorse(): void {
        self::assertSame([], SkillLint::warnings(self::bundle('Проверяет код, когда просят линтер', 'См. references/rules.md', ['references/rules.md' => 'Правила.'])));
        $warnings = SkillLint::warnings(self::bundle('Линтер проекта', str_repeat("строка\n", 600), [
            'references/rules.md' => 'Подробнее — references/deep.md',
            'references/deep.md' => 'Глубоко.',
        ]));
        self::assertCount(5, $warnings, implode("\n", $warnings));
        $all = implode("\n", $warnings);
        self::assertStringContainsString('когда', $warnings[0]);
        self::assertStringContainsString('600', $warnings[1]);
        self::assertStringContainsString('файл references/rules.md не назван', $all);
        self::assertStringContainsString('файл references/deep.md не назван', $all);
        self::assertStringContainsString('файл references/rules.md ссылается на references/deep.md', $all);
        self::assertSame('', SkillLint::tail(self::bundle('Для проверки кода', 'Шаги.')));
    }

    public function testTheIndexOverItsBudgetKeepsEveryNameAndTheDescriptionsOfTheSkillsInUse(): void {
        $sandbox = new FakeSandbox();
        // forty skills a place: the member's and the global ones together go over the budget
        foreach ([5 => 's', \OpenCCK\App\Skill\SkillLibrary::AGENT_OWNERS => 'g'] as $holder => $prefix) {
            for ($i = 0; $i < 40; $i++) {
                $name = sprintf('%s%02d', $prefix, $i);
                $sandbox->files[$holder]['.mercurius/skills/' . $name . '/SKILL.md'] = "---\nname: {$name}\ndescription: {$name} " . str_repeat('д', 110) . "\n---\n\nТело.";
            }
        }
        $library = new SkillLibrary([], $sandbox, static fn(int $id): SandboxLimits => new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), static fn(): int => 1);
        $usage = new InMemorySkillUsageRepository();
        $library->useUsage($usage);
        $member = new Member(5, MemberType::Human, Role::user(), 'Вася');
        $usage->touch('5:.mercurius/skills', 's07');
        $usage->pin('5:.mercurius/skills', 's33', true);
        $index = $library->index($member, null);
        self::assertLessThanOrEqual(SkillLibrary::INDEX_BUDGET, mb_strlen(substr($index, (int) strpos($index, "\n") + 1)), 'the list after the head fits the budget');
        for ($i = 0; $i < 40; $i++) {
            self::assertStringContainsString(sprintf('- s%02d', $i), $index, 'every name stays');
            self::assertStringContainsString(sprintf('- g%02d', $i), $index, 'every name stays');
        }
        self::assertStringContainsString('- s07: s07 д', $index, 'the opened skill keeps its description');
        self::assertStringContainsString('- s33: s33 д', $index, 'the pinned skill keeps its description');
        self::assertStringContainsString('- g00 [', $index, 'a never opened one goes bare');
    }

    public function testTheSameTextIsNotGivenTwiceInARun(): void {
        $sandbox = new FakeSandbox();
        $sandbox->files[5]['.mercurius/skills/lint/SKILL.md'] = "---\nname: lint\ndescription: Для проверки кода\n---\n\nЗапусти линтер.";
        $library = new SkillLibrary([], $sandbox, static fn(int $id): SandboxLimits => new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), static fn(): int => 1);
        $tool = new SkillViewTool($library, static fn(): ?Project => null);
        $member = new Member(5, MemberType::Human, Role::user(), 'Вася');
        $context = static fn(int $run): ToolContext => new ToolContext($run, 1, $member, new NullCancellation(), null);
        self::assertStringContainsString('Запусти линтер.', $tool->execute(['name' => 'lint'], $context(1))->content);
        $again = $tool->execute(['name' => 'lint'], $context(1))->content;
        self::assertStringNotContainsString('Запусти линтер.', $again);
        self::assertStringContainsString('уже открыт', $again);
        self::assertStringContainsString('Запусти линтер.', $tool->execute(['name' => 'lint'], $context(2))->content, 'another run gets it whole');
        $sandbox->files[5]['.mercurius/skills/lint/SKILL.md'] = "---\nname: lint\ndescription: Для проверки кода\n---\n\nЗапусти линтер дважды.";
        self::assertStringContainsString('дважды', $tool->execute(['name' => 'lint'], $context(1))->content, 'a changed text is given again');
    }
}
