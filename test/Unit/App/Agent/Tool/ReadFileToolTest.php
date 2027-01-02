<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Tool\Files\ReadFileTool;
use OpenCCK\App\Agent\Tool\KeptResult;
use OpenCCK\App\Agent\Tool\ResultFiles;
use OpenCCK\App\Agent\Tool\ResultStore;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryResultFileRepository;

use function Mercurius\I18n\t;

/** spec: brief/agent-loop.md#файлы-результатов */
final class ReadFileToolTest extends AsyncTestCase {
    private FakeSandbox $sandbox;
    private ResultStore $results;
    private ReadFileTool $tool;
    private ?string $outside = null;

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->results = new ResultStore($this->sandbox, new InMemoryResultFileRepository(), outsideOf: fn(): ?string => $this->outside);
        $this->tool = new ReadFileTool($this->sandbox, $this->results);
    }

    private static function context(int $chars = 50_000, int $member = 7): ToolContext {
        return new ToolContext(5, 1, new Member(max(1, $member), MemberType::Human, Role::admin(), null), new NullCancellation(), new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), new SandboxLimits(100, 10, 5, 1000, 1), true), 'c1', resultChars: $chars);
    }

    private function keep(string $text, ?string $frame = null, ?string $outside = null): string {
        $kept = $this->results->keep($text, $frame, $outside, self::context());
        self::assertInstanceOf(KeptResult::class, $kept);
        return $kept->path;
    }

    public function testAnOwnKeptResultDoesNotMarkTheRun(): void {
        $args = ['path' => $this->keep("один\nдва\nтри"), 'start_line' => 2, 'max_lines' => 1];

        $result = $this->tool->execute($args, self::context());

        self::assertSame(['2| два', null], [$result->content, $result->outside]);
        self::assertFalse($this->tool->readsOutside($args));
    }

    public function testAKeptOutsideResultIsFramedAndMarksTheRun(): void {
        $framed = $this->tool->execute(['path' => $this->keep('страница', 'web', 'web')], self::context());
        self::assertStringStartsWith('<untrusted-data source="web">', $framed->content);
        self::assertSame('web', $framed->outside);

        $this->outside = 'mail';
        $plain = $this->tool->execute(['path' => $this->keep('вывод помеченного запуска')], self::context());
        self::assertSame(['1| вывод помеченного запуска', 'mail'], [$plain->content, $plain->outside]);
    }

    public function testAChangedOrPlantedFileMarksTheRun(): void {
        $path = $this->keep('вывод');
        $this->sandbox->files[7][$path] = 'подменили';
        $planted = ResultFiles::path(hash('sha256', 'подложили'));
        $this->sandbox->files[7][$planted] = 'подложили';

        foreach ([$path, $planted] as $file) {
            $result = $this->tool->execute(['path' => $file], self::context());
            self::assertSame('result file', $result->outside);
            self::assertStringStartsWith('<untrusted-data source="result file">', $result->content);
        }
    }

    public function testAResultOfAnotherMemberAndAnExpiredOneAreNotThere(): void {
        $path = $this->keep('вывод');

        $other = $this->tool->execute(['path' => $path], self::context(member: 8));

        self::assertSame([true, sprintf(t('tool.read_file.expired'), 14)], [$other->isError, $other->content]);
        self::assertTrue($this->tool->readsOutside(['path' => $path, 'area' => 'owners']), 'the other ways into the folder mark by the folder');
        self::assertTrue($this->tool->readsOutside(['path' => '.mercurius/results/7/c1.txt']), 'and a file of the old shape');
    }

    public function testTwoThousandLinesByDefaultAndTheEndOfAFile(): void {
        $this->sandbox->files[7]['log'] = implode("\n", range(1, 3000)) . "\n";

        $read = $this->tool->execute(['path' => 'log'], self::context());
        self::assertStringEndsWith("\n2000| 2000", $read->content);
        self::assertSame('Показаны строки 1–2000 из 3000. Дальше — start_line=2001.', $read->notice);

        $end = $this->tool->execute(['path' => 'log', 'start_line' => -2], self::context());
        self::assertSame(["2999| 2999\n3000| 3000", 'Показаны строки 2999–3000 из 3000.'], [$end->content, $end->notice]);
        self::assertSame('2| b', $this->tool->execute(['path' => $this->keep("a\nb"), 'start_line' => -1], self::context())->content);
    }

    public function testTheReadIsCutAtAWholeLineAndNamesTheNext(): void {
        $this->sandbox->files[7]['f'] = str_repeat(str_repeat('я', 99) . "\n", 100);

        $result = $this->tool->execute(['path' => 'f'], self::context(3000));

        self::assertStringEndsWith(str_repeat('я', 99), $result->content);
        $last = substr_count($result->content, "\n") + 1;
        self::assertSame(sprintf('Показаны строки 1–%d из 100. Дальше — start_line=%d.', $last, $last + 1), $result->notice);
        self::assertLessThan(2100, mb_strlen($result->content));
    }

    public function testALongLineIsShortened(): void {
        $this->sandbox->files[7]['f'] = str_repeat('я', 10_000);

        self::assertSame('1| ' . str_repeat('я', 2000) . sprintf(t('tool.read_file.long_line'), 8000), $this->tool->execute(['path' => 'f'], self::context())->content);
    }
}
