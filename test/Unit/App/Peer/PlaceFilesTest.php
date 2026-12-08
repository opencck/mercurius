<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use DateTimeImmutable;
use OpenCCK\App\Peer\PeerPlaceAccess;
use OpenCCK\App\Peer\PlaceFiles;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository;
use PHPUnit\Framework\TestCase;

/** spec: brief/network.md#чтение-мест-агентами */
final class PlaceFilesTest extends TestCase {
    private InMemoryPlaceFeedRepository $feed;
    private int $now = 1_800_000_000;
    /** @var list<string> */
    private array $downloads = [];

    protected function setUp(): void {
        $this->feed = new InMemoryPlaceFeedRepository();
    }

    private function files(?string $base = 'https://agent.example'): PlaceFiles {
        return new PlaceFiles($this->feed, function (string $fileId, int $max): ?string {
            $this->downloads[] = $fileId;
            return $fileId === 'AgACvoice' ? 'OggS-voice' : null;
        }, str_repeat('k', 32), $base, fn(): int => $this->now);
    }

    private static function place(string $chat = '-100', string $thread = '7'): PeerPlaceAccess {
        return new PeerPlaceAccess(PeerPlaceAccess::idOf($chat, $thread), 'Youtube', 'telegram', $chat, $thread, null, PeerPlaceAccess::VIA_STREAM, false);
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private static function png(int $width, int $height): string {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    /** @param list<array{kind: string, name: string, mime: ?string, size: ?int, fileId: string, duration: ?int, width: ?int, height: ?int, kept: bool}> $files */
    private function put(string $messageId, string $author, string $text, array $files = [], string $chat = '-100', string $thread = '7'): int {
        return $this->feed->put(new PlaceFeedEntry(0, 'telegram', $chat, $thread, $messageId, $author, $author === PlaceFeedEntry::BOT ? '' : 'Аня', $text, null, $files, new DateTimeImmutable('2026-12-04T10:0' . $messageId . ':00Z')));
    }

    public function testThePageShowsWhoWroteWhatAndTheFilesByNumber(): void {
        $this->put('1', PlaceFeedEntry::PERSON, 'сделай кадр', [['kind' => 'voice', 'name' => 'voice-1.ogg', 'mime' => 'audio/ogg', 'size' => 10, 'fileId' => 'AgACvoice', 'duration' => 3, 'width' => null, 'height' => null, 'kept' => false]]);
        $this->put('2', PlaceFeedEntry::BOT, 'готово');

        $page = $this->files()->page(self::place(), null, null, null, 50);
        $entries = $page['entries'];

        self::assertSame('-100/7', $page['place']);
        self::assertSame(['kind' => 'person', 'name' => 'Аня', 'messenger' => 'telegram'], array_diff_key((array) ($entries[0]['from'] ?? []), ['id' => true]));
        self::assertSame([['no' => 0, 'kind' => 'voice', 'name' => 'voice-1.ogg', 'mimeType' => 'audio/ogg', 'size' => 10, 'duration' => 3]], $entries[0]['files'] ?? null, 'no id of the messenger: it is of no use to an agent');
        self::assertSame([['kind' => 'bot'], 'готово'], [$entries[1]['from'] ?? null, $entries[1]['text'] ?? null]);
        self::assertSame($entries[0]['id'] ?? null, $page['before'] ?? null);
    }

    public function testAFileOfAPersonIsTakenFromTheMessengerAndASmallSoundIsGivenWhole(): void {
        $entry = $this->put('1', PlaceFeedEntry::PERSON, '', [['kind' => 'voice', 'name' => 'voice-1.ogg', 'mime' => 'audio/ogg', 'size' => 10, 'fileId' => 'AgACvoice', 'duration' => 3, 'width' => null, 'height' => null, 'kept' => false]]);

        $file = $this->files()->file(self::place(), $entry, 0);

        self::assertIsArray($file);
        self::assertSame(['voice-1.ogg', 'audio/ogg', 10, base64_encode('OggS-voice')], [$file['filename'], $file['mediaType'], $file['size'], $file['raw']]);
        self::assertSame(base64_encode('OggS-voice'), $file['audio']);
        self::assertSame(['AgACvoice'], $this->downloads);
        self::assertStringStartsWith('https://agent.example/files/place/', self::str($file, 'link'));
        self::assertSame(gmdate('Y-m-d\TH:i:s\Z', $this->now + PlaceFiles::LINK_SECONDS), $file['expires']);
    }

    public function testAPictureOfTheBotGetsAPreviewTheModelCanSee(): void {
        $entry = $this->put('1', PlaceFeedEntry::BOT, 'кадр', [['kind' => 'photo', 'name' => 'frame.png', 'mime' => 'image/png', 'size' => 1, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true]]);
        $this->feed->keep($entry, 0, self::png(3000, 1000));

        $file = $this->files()->file(self::place(), $entry, 0);

        self::assertIsArray($file);
        $preview = base64_decode(self::str($file, 'preview'), true);
        self::assertIsString($preview);
        $size = getimagesizefromstring($preview);
        self::assertIsArray($size);
        self::assertSame([PlaceFiles::PREVIEW_SIDE, 523, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        self::assertLessThanOrEqual(PlaceFiles::PREVIEW_BYTES, strlen($preview));
    }

    public function testABrokenPictureHasNoPreviewButIsStillGiven(): void {
        $entry = $this->put('1', PlaceFeedEntry::BOT, '', [['kind' => 'photo', 'name' => 'frame.png', 'mime' => 'image/png', 'size' => 4, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true]]);
        $this->feed->keep($entry, 0, 'oops');

        $file = $this->files()->file(self::place(), $entry, 0);

        self::assertIsArray($file);
        self::assertArrayNotHasKey('preview', $file);
        self::assertSame(base64_encode('oops'), $file['raw']);
    }

    public function testAFileOfAnotherPlaceOrAMissingOneIsRefused(): void {
        $entry = $this->put('1', PlaceFeedEntry::BOT, '', [['kind' => 'photo', 'name' => 'f.png', 'mime' => 'image/png', 'size' => 4, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true]], chat: '-200');
        $this->feed->keep($entry, 0, 'PNG!');

        self::assertIsString($this->files()->file(self::place(), $entry, 0), 'the entry is of another place');
        self::assertIsString($this->files()->file(self::place('-200', '7'), $entry, 3), 'no such file');
        self::assertIsString($this->files()->file(self::place('-200', '7'), 999, 0), 'no such entry');
    }

    public function testTheLinkGivesTheFileUntilItExpiresAndAForgedOneNothing(): void {
        $entry = $this->put('1', PlaceFeedEntry::BOT, '', [['kind' => 'video', 'name' => 'clip.mp4', 'mime' => 'video/mp4', 'size' => 4, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true]]);
        $this->feed->keep($entry, 0, 'MP4!');
        $files = $this->files();
        $file = $files->file(self::place(), $entry, 0);
        self::assertIsArray($file);
        $token = substr(self::str($file, 'link'), strlen('https://agent.example/files/place/'));

        self::assertSame(['name' => 'clip.mp4', 'mediaType' => 'video/mp4', 'bytes' => 'MP4!'], $files->byToken($token));
        self::assertNull($files->byToken($token . 'x'));
        self::assertNull($files->byToken(strtr($token, 'A', 'B') === $token ? 'A' . $token : strtr($token, 'A', 'B')));
        $this->now += PlaceFiles::LINK_SECONDS + 1;
        self::assertNull($files->byToken($token), 'expired');
    }

    public function testWithoutAnAddressThereIsNoLink(): void {
        $entry = $this->put('1', PlaceFeedEntry::BOT, '', [['kind' => 'document', 'name' => 'a.txt', 'mime' => 'text/plain', 'size' => 2, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true]]);
        $this->feed->keep($entry, 0, 'hi');

        $file = $this->files(null)->file(self::place(), $entry, 0);

        self::assertIsArray($file);
        self::assertArrayNotHasKey('link', $file);
    }

    /** spec: brief/network.md#личка-агента-как-место */
    public function testThePrivatePlaceReadsEveryConversationOfTheAgent(): void {
        foreach (['ctx-1' => '1', 'ctx-2' => '2'] as $context => $n) {
            $this->feed->put(new PlaceFeedEntry(0, 'a2a', 'a2a-9', $context, 'task-' . $n . ':in', PlaceFeedEntry::PERSON, 'claude', 'вопрос ' . $n, null, [], new DateTimeImmutable('2026-12-04T10:0' . $n . ':00Z')));
        }
        $file = $this->feed->put(new PlaceFeedEntry(0, 'a2a', 'a2a-9', 'ctx-2', 'task-2:file:0', PlaceFeedEntry::BOT, '', '', null, [['kind' => 'document', 'name' => 'a.txt', 'mime' => 'text/plain', 'size' => 2, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true]], new DateTimeImmutable('2026-12-04T10:03:00Z')));
        $this->feed->keep($file, 0, 'hi');
        $private = new PeerPlaceAccess('private', 'private', 'a2a', 'a2a-9', '*', null, 'own', false);

        $page = $this->files()->page($private, null, null, null, 50);

        self::assertSame([['вопрос 1', 'ctx-1'], ['вопрос 2', 'ctx-2']], array_map(static fn(array $e): array => [$e['text'] ?? null, $e['context'] ?? null], array_slice($page['entries'], 0, 2)));
        self::assertIsArray($this->files()->file($private, $file, 0));
        self::assertIsString($this->files()->file(new PeerPlaceAccess('private', 'private', 'a2a', 'a2a-8', '*', null, 'own', false), $file, 0), 'the private conversation of another agent');
    }

    /** spec: brief/network.md#кто-пишет-в-ленте — people are told apart by a steady number, not by a name they may share */
    public function testEveryPersonHasASteadyNumberAndTheAgentOwnerIsMarked(): void {
        $at = new DateTimeImmutable('2026-12-04T10:00:00Z');
        foreach ([['1', '111', 'Аня'], ['2', '222', 'Аня'], ['3', '111', 'Аня Новая'], ['4', '42', 'Сергей']] as [$id, $user, $name]) {
            $this->feed->put(new PlaceFeedEntry(0, 'telegram', '-100', '7', $id, PlaceFeedEntry::PERSON, $name, 'm' . $id, null, [], $at, $user));
        }
        $files = new PlaceFiles($this->feed, static fn(): ?string => null, str_repeat('k', 32), null, fn(): int => $this->now, static fn(string $messenger, string $user): bool => $user === '42');

        $from = array_map(static fn(array $e): mixed => $e['from'] ?? null, $files->page(self::place(), null, null, null, 10)['entries']);

        self::assertIsArray($from[0]);
        self::assertIsArray($from[1]);
        self::assertIsArray($from[2]);
        self::assertNotSame($from[0]['id'], $from[1]['id'], 'two people of one name are two');
        self::assertSame($from[0]['id'], $from[2]['id'], 'one person who changed the name is one');
        $sign = self::str($from[0], 'id');
        self::assertMatchesRegularExpression('~^u-[0-9a-f]{8}$~', $sign);
        self::assertStringNotContainsString('111', $sign, 'the number of the messenger is not given away');
        self::assertIsArray($from[3]);
        self::assertSame(['kind' => 'person', 'name' => 'Сергей', 'id' => self::str($from[3], 'id'), 'messenger' => 'telegram', 'owner' => true], $from[3]);
        self::assertArrayNotHasKey('owner', $from[0]);
    }

    public function testAnAgentOfTheNetworkIsNamedByItsNumber(): void {
        $this->feed->put(new PlaceFeedEntry(0, 'a2a', 'a2a-9', 'ctx-1', 'task-1:in', PlaceFeedEntry::PERSON, 'claude', 'вопрос', null, [], new DateTimeImmutable(), 'agent-9'));

        $page = $this->files()->page(new PeerPlaceAccess('private', 'private', 'a2a', 'a2a-9', '*', null, 'own', false), null, null, null, 10);

        self::assertSame(['kind' => 'person', 'name' => 'claude', 'id' => 'agent-9'], $page['entries'][0]['from'] ?? null);
    }

    /** @param array<array-key, mixed> $data */
    private static function str(array $data, string $key): string {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_string($value) ? $value : '';
    }
}
