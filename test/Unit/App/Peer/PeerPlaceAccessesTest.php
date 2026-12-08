<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Peer\PeerPlaceAccesses;
use OpenCCK\App\Peer\ProjectWatch;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryPlaceStreamRepository;
use OpenCCK\Test\Support\InMemoryProjectLinkRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;

/**
 * spec: brief/network.md#сообщения-агента-в-места — where an agent of the network may write: a writable stream or a
 * project at the level write
 */
final class PeerPlaceAccessesTest extends AsyncTestCase {
    private InMemoryPlaceStreamRepository $streams;
    private InMemoryProjectRepository $projects;
    private PeerPlaceAccesses $places;
    private Member $agent;

    protected function setUp(): void {
        parent::setUp();
        $members = new InMemoryMemberRepository();
        $members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->agent = $members->createAgent('helper', Role::user());
        $this->streams = new InMemoryPlaceStreamRepository();
        $this->projects = new InMemoryProjectRepository();
        // the approved groups and the owner's private chat are open; the group -100999 is not approved
        $open = static fn(string $messenger, string $chatId): bool => $messenger === 'telegram' && in_array($chatId, ['-100500', '-100600', '42'], true);
        $this->places = new PeerPlaceAccesses($this->streams, $this->projects, new ProjectWatch($this->projects, new InMemoryProjectLinkRepository()), $open);
    }

    public function testWritableStreamIsAPlace(): void {
        $this->streams->grant($this->agent->id, 'telegram', '-100500', '7', 'the topic -100500/7', null);

        $places = $this->places->of($this->agent);

        self::assertCount(1, $places);
        self::assertSame(['-100500/7', 'stream', 'telegram', '-100500', '7'], [$places[0]->id, $places[0]->via, $places[0]->messenger, $places[0]->chatId, $places[0]->threadId]);
        self::assertSame('-100500/7', $this->places->find($this->agent, '-100500/7')?->id);
    }

    public function testReadOnlyStreamIsNot(): void {
        $this->streams->grant($this->agent->id, 'telegram', '-100500', '', 'the chat', null, false);

        self::assertSame([], $this->places->of($this->agent));
        self::assertNull($this->places->find($this->agent, '-100500'));
    }

    public function testWholeChatStreamCoversItsTopics(): void {
        $this->streams->grant($this->agent->id, 'telegram', '-100500', '', 'the chat', null);

        $topic = $this->places->find($this->agent, '-100500/7');

        self::assertSame(['-100500', '7', 'stream'], [$topic?->chatId, $topic?->threadId, $topic?->via]);
        self::assertNull($this->places->find($this->agent, '-100600/7'), 'another chat is not covered');
    }

    public function testProjectWriteLevelGivesItsPlaces(): void {
        $project = $this->projects->create('Сайт', '');
        $this->projects->activate('telegram', '-100600', $project->id, '3');
        $this->projects->share($project->id, $this->agent->id, 'write', null);

        $places = $this->places->of($this->agent);

        self::assertCount(1, $places);
        self::assertSame(['-100600/3', 'project', $project->id], [$places[0]->id, $places[0]->via, $places[0]->project]);
        $ofProject = $this->places->ofProject($this->agent, 'Сайт');
        self::assertIsArray($ofProject);
        self::assertSame($project->id, $ofProject[0]);
        self::assertSame('-100600/3', $ofProject[1][0]->id);
    }

    public function testProjectReadLevelGivesNone(): void {
        $project = $this->projects->create('Сайт', '');
        $this->projects->activate('telegram', '-100600', $project->id, '3');
        $this->projects->share($project->id, $this->agent->id, 'read', null);

        self::assertSame([], $this->places->of($this->agent));
        self::assertIsString($this->places->ofProject($this->agent, 'Сайт'));
        self::assertIsString($this->places->ofProject($this->agent, 'Нет такого'));
    }

    /** spec: brief/network.md#чтение-мест-агентами — reading needs any stream of the place or a project at the level read */
    public function testAReadOnlyStreamAndAProjectAtReadArePlacesToReadNotToWrite(): void {
        $this->streams->grant($this->agent->id, 'telegram', '-100500', '', 'the chat', null, false);
        $project = $this->projects->create('Сайт', '');
        $this->projects->activate('telegram', '-100600', $project->id, '3');
        $this->projects->share($project->id, $this->agent->id, 'read', null);

        $read = $this->places->of($this->agent, true);

        self::assertSame([['-100500', false, false], ['-100600/3', false, false], ['private', false, false]], array_map(static fn($p): array => [$p->id, $p->write, $p->toArray()['ask']], $read));
        self::assertFalse($this->places->find($this->agent, '-100500/7', true)?->write, 'a topic of a chat read whole');
        self::assertNull($this->places->find($this->agent, '-100500/7'), 'still no writing there');
        self::assertNull($this->places->find($this->agent, '-100999', true));
    }

    public function testAWritableStreamReadsAsWritable(): void {
        $this->streams->grant($this->agent->id, 'telegram', '-100500', '7', 'the topic', null);

        self::assertTrue($this->places->of($this->agent, true)[0]->write);
        self::assertTrue($this->places->of($this->agent, true)[0]->toArray()['write']);
    }

    /** spec: brief/network.md#личка-агента-как-место — its own private conversation is a place every agent reads, writes nowhere */
    public function testThePrivateConversationOfTheAgentIsAPlaceToReadOnly(): void {
        $read = $this->places->of($this->agent, true);

        self::assertSame([['private', 'a2a', 'a2a-' . $this->agent->id, '*', false, false]], array_map(static fn($p): array => [$p->id, $p->messenger, $p->chatId, $p->threadId, $p->write, $p->toArray()['ask']], $read));
        self::assertSame('private', $this->places->find($this->agent, 'private', true)?->id);
        self::assertNull($this->places->find($this->agent, 'private'), 'no post or ask there: message_send writes there');
        self::assertSame([], $this->places->of($this->agent));
    }

    public function testUnapprovedGroupIsNotAPlace(): void {
        $this->streams->grant($this->agent->id, 'telegram', '-100999', '', 'the chat', null);
        $project = $this->projects->create('Чужой', '');
        $this->projects->activate('telegram', '-100999', $project->id, '4');
        $this->projects->share($project->id, $this->agent->id, 'write', null);

        self::assertSame([], $this->places->of($this->agent));
        self::assertNull($this->places->find($this->agent, '-100999/4'));
    }

    public function testPrivateStreamIsAgentOwnersChat(): void {
        $this->streams->grant($this->agent->id, 'telegram', '42', '', 'the owner\'s private chat', null);

        $places = $this->places->of($this->agent);

        self::assertCount(1, $places);
        self::assertSame(['42', '42', '', 'the owner\'s private chat'], [$places[0]->id, $places[0]->chatId, $places[0]->threadId, $places[0]->title]);
    }
}
