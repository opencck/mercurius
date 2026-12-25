<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Service\ProjectCommands;
use OpenCCK\App\Service\ProjectRemovalCards;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use PHPUnit\Framework\TestCase;

/** spec: brief/members.md#удаление-проекта — `/project new` and `/project delete` */
final class ProjectRemovalCardsTest extends TestCase {
    private InMemoryProjectRepository $projects;
    private FakeMessenger $messenger;
    private ProjectRemovalCards $cards;
    private ProjectCommands $commands;
    private int $now = 1_000_000;

    protected function setUp(): void {
        parent::setUp();
        $this->projects = new InMemoryProjectRepository();
        $this->messenger = new FakeMessenger();
        $this->cards = new ProjectRemovalCards($this->projects, $this->messenger, function (Project $p): string {
            $this->projects->delete($p->id);
            return 'Удалён ' . $p->name;
        }, now: fn(): int => $this->now);
        $this->commands = new ProjectCommands($this->projects);
        $this->commands->useRemoval($this->cards);
    }

    /** @return array{string, string} the data of the buttons of the last message: yes and no */
    private function buttons(): array {
        $out = ['', ''];
        foreach ($this->messenger->buttons as $rows) {
            $out = [$rows[0][0]->data ?? '', $rows[0][1]->data ?? ''];
        }
        return $out;
    }

    private function press(string $data): string {
        $this->cards->handleCallback(new IncomingCallback('telegram', 'cb', '42', '42', null, '7', $data, '1'));
        $text = '';
        foreach ($this->messenger->log as $entry) {
            $text = $entry[2];
        }
        return $text;
    }

    public function testANewProjectLeavesTheChatWhereItWas(): void {
        self::assertStringContainsString('Проект «Сад» создан', (string) $this->commands->project('telegram', '42', ' new Сад'));
        self::assertNotNull($this->projects->byName('Сад'));
        self::assertNull($this->projects->active('telegram', '42'));
        self::assertStringContainsString('уже есть', (string) $this->commands->project('telegram', '42', 'new сад'));
        self::assertStringContainsString('/project new', (string) $this->commands->project('telegram', '42', 'new'));
        self::assertStringContainsString('одна строка', (string) $this->commands->project('telegram', '42', "new а\nб"));
    }

    public function testDeletingAsksFirstAndTheButtonDecides(): void {
        $id = $this->projects->create('Сад', '')->id;
        self::assertNull($this->commands->project('telegram', '42', 'delete сад'));
        self::assertStringContainsString('Удалить проект «Сад»', $this->messenger->log[0][2]);
        self::assertNotNull($this->projects->find($id), 'nothing goes before the press');
        [$yes, $no] = $this->buttons();

        self::assertStringContainsString('остаётся', $this->press($no));
        self::assertNotNull($this->projects->find($id));
        self::assertStringContainsString('Удалён Сад', $this->press($yes));
        self::assertNull($this->projects->find($id));
        self::assertStringContainsString('уже нет', $this->press($yes));
    }

    public function testAnOldQuestionDecidesNothing(): void {
        $id = $this->projects->create('Сад', '')->id;
        $this->commands->project('telegram', '42', 'delete Сад');
        [$yes] = $this->buttons();
        $this->now += ProjectRemovalCards::TTL + 1;
        self::assertStringContainsString('десяти минут', $this->press($yes));
        self::assertNotNull($this->projects->find($id));
    }

    public function testAProjectThatIsNotThereIsNamedAndNotCreated(): void {
        self::assertStringContainsString('Проекта «Сад» нет', (string) $this->commands->project('telegram', '42', 'delete Сад'));
        self::assertStringContainsString('/project delete', (string) $this->commands->project('telegram', '42', 'delete'));
        self::assertSame([], $this->projects->projects);
    }
}
