<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Tools;

use OpenCCK\Test\Tools\GlossaryCheck;
use OpenCCK\Test\Tools\GlossaryRule;
use PHPUnit\Framework\TestCase;

/**
 * The check of the words: the rules and the entries are read from the glossary, the files are judged by their scope,
 * a count above the baseline fails.
 *
 * spec: brief/glossary.md#как-пользоваться-словарём
 */
final class GlossaryCheckTest extends TestCase {
    private const GLOSSARY = <<<'MD'
        # Словарь сущностей

        ## Волны

        | Волна | Группа | Состояние |
        |---|---|---|
        | В1 | Люди и роли | пройдена |
        | В2 | Места | не начата |

        ## Правила проверки

        | Правило | Что | Где | Шаблон | Кроме |
        |---|---|---|---|---|
        | G-01 | «владелец» без уточнения | spec | `[Вв]ладел[а-яё]*(?![а-яё])(?!\s+(?:агента\|проекта)(?![а-яё]))` | `[Рр]ешени[а-яё]* владельца` |
        | G-03 | `principal` | code, en | `[Pp]rincipal` | |

        ## Сущности по группам

        ### Люди и роли (В1)

        | № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
        |---|---|---|---|---|---|
        | Л-6 | участник | member (`Member` — класс остаётся) | Тот, кто пишет агенту | [Участники](participants.md#участники) | `Member` |
        | Л-7 | тип участника | member type (`MemberType`; сейчас `MemberKind`) | Человек или агент | | `MemberKind` |
        | Л-9 | собеседник | sender | Чьё сообщение запустило запуск | | `who` |

        ### Места (В2)

        | № | Русское имя | Английское имя | Что это | Где описано | Сейчас в коде |
        |---|---|---|---|---|---|
        | М-1 | мессенджер | messenger (`Messenger`) | Telegram, Slack | | `Channel` |
        MD;

    public function testTheRulesAreReadFromTheTableWithTheirPipesUnescaped(): void {
        $rules = GlossaryCheck::rules(self::GLOSSARY);

        self::assertSame(['G-01', 'G-03'], array_map(static fn(GlossaryRule $r): string => $r->id, $rules));
        self::assertSame(['spec'], $rules[0]->scopes);
        self::assertSame(['code', 'en'], $rules[1]->scopes);
        self::assertStringContainsString('(?:агента|проекта)', $rules[0]->pattern);
        self::assertSame('[Рр]ешени[а-яё]* владельца', $rules[0]->except);
        self::assertNull($rules[1]->except);
    }

    public function testAQualifiedOwnerAndTheAllowedFormulaAreNotCounted(): void {
        $rule = GlossaryCheck::rules(self::GLOSSARY)[0];
        $text = "Владелец агента решает.\nРешение владельца 2026-12-08.\nВладелец меняет.\nвладельцы и владельцу проекта";

        self::assertSame([3 => 1, 4 => 1], GlossaryCheck::matches($rule, $text));
    }

    public function testAQualifierOnTheNextLineCounts(): void {
        $rule = GlossaryCheck::rules(self::GLOSSARY)[0];
        $text = "не выше политики владельца\nпроекта; владелец\nменяет";

        self::assertSame([2 => 1], GlossaryCheck::matches($rule, $text));
    }

    public function testEveryOccurrenceOnALineIsCounted(): void {
        $rule = GlossaryCheck::rules(self::GLOSSARY)[1];

        self::assertSame([1 => 2], GlossaryCheck::matches($rule, '$principal->principalId'));
        self::assertSame([], GlossaryCheck::matches($rule, '$member->id'));
    }

    public function testAFileIsJudgedByItsScope(): void {
        self::assertSame('spec', GlossaryCheck::scope('brief/participants.md'));
        self::assertSame('spec', GlossaryCheck::scope('packages/peer/BRIEF.md'));
        self::assertSame('spec', GlossaryCheck::scope('services/web/README.ru.md'));
        self::assertSame('spec', GlossaryCheck::scope('CLAUDE.md'));
        self::assertSame('journal', GlossaryCheck::scope('brief/history.md'));
        self::assertSame('journal', GlossaryCheck::scope('packages/README.md'));
        self::assertSame('ru', GlossaryCheck::scope('packages/i18n/lang/ru.php'));
        self::assertSame('en', GlossaryCheck::scope('packages/i18n/lang/en.php'));
        self::assertNull(GlossaryCheck::scope('packages/i18n/lang/zh.php'));
        self::assertSame('code', GlossaryCheck::scope('src/Domain/Entity/Member.php'));
        self::assertSame('code', GlossaryCheck::scope('clients/connect/main.go'));
        self::assertSame('code', GlossaryCheck::scope('clients/desktop/src/App.vue'));
    }

    public function testTheGlossaryHistoryAndForeignFilesAreNotJudged(): void {
        foreach ([
            'brief/glossary.md', 'migrations/0002_principals_conversations.sql', 'migrations/0001.php',
            'packages/memory/migrations/0016_memory_facts.sql', 'docs/notes/hermes-agent.md', 'references/x/a.php',
            'vendor/a/b.php', 'clients/desktop/node_modules/x/index.js', 'plans/x.md', 'ROADMAP_REFACTORING.md',
            'graphify-out/GRAPH_REPORT.md', '.claude/skills/x/SKILL.md', 'composer.lock', 'test/Unit/Tools/GlossaryCheckTest.php',
            'test/Integration/UpgradeTest.php',
        ] as $path) {
            self::assertNull(GlossaryCheck::scope($path), $path);
        }
    }

    public function testOnlyEntriesOfAPassedWaveAreInForce(): void {
        $entries = GlossaryCheck::entriesInForce(self::GLOSSARY);

        self::assertSame(['Л-6' => 'Member', 'Л-7' => 'MemberType'], $entries, 'Л-9 names no class, М-1 waits for its wave');
    }

    public function testAClassInForceMustExistAndPointToTheSpecification(): void {
        $classes = ['Member' => "/**\n * A participant.\n *\n * spec: brief/participants.md#кто-такой-участник — who writes\n */", 'MemberKind' => '/** Human or agent. */'];

        self::assertSame(
            ['Л-7: no class MemberType'],
            GlossaryCheck::classLinks(['Л-6' => 'Member', 'Л-7' => 'MemberType'], $classes),
        );
        self::assertSame(
            ['Л-6: the docblock of Member has no spec:'],
            GlossaryCheck::classLinks(['Л-6' => 'Member'], ['Member' => '/** A participant. */']),
        );
    }

    public function testACountAboveTheBaselineFailsAndBelowItIsReported(): void {
        $counts = ['G-01' => ['' => 5, 'packages/i18n' => 2], 'G-03' => ['' => 10]];
        $baseline = ['G-01' => ['' => 5, 'packages/i18n' => 1], 'G-03' => ['' => 12]];

        [$grown, $shrunk] = GlossaryCheck::compare($counts, $baseline);

        self::assertSame(['G-01 packages/i18n: 2 > 1'], $grown);
        self::assertSame(['G-03 (main): 10 < 12'], $shrunk);
    }

    public function testARuleMissingFromTheBaselineCountsFromZero(): void {
        [$grown] = GlossaryCheck::compare(['G-09' => ['' => 3]], []);

        self::assertSame(['G-09 (main): 3 > 0'], $grown);
    }
}
