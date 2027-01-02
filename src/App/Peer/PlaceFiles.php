<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;
use DateTimeImmutable;
use Mercurius\Peer\A2a;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Domain\Repository\PlaceFeedRepository;

/**
 * The feed of a place as an agent of the network reads it, and its files in the shapes clients of MCP pass to their
 * models: a picture made small enough to be seen, a short sound whole, and a signed link for half an hour.
 *
 * spec: brief/network.md#чтение-мест-агентами
 * ref: references/hermes-agent/tools/mcp_tool_content.py@e96221fa:L130-L175 (_mcp_native_image_part) — a client of MCP gives a model at most 1568
 *      points on the long side; the server makes the picture that small itself, so every client can see it
 */
final class PlaceFiles {
    public const PAGE_MAX = 100;
    public const PREVIEW_SIDE = 1568;
    public const PREVIEW_BYTES = 1_000_000;
    public const AUDIO_MAX = 2_000_000;
    public const LINK_SECONDS = 1800;

    /**
     * @param Closure(string, int): ?string $download a file of the messenger by its id, at most so many bytes
     * @param string $key signs the links and the signs of people; steady, so a person keeps one sign across starts
     * @param string|null $base the address of this Mercurius; null — no links
     * @param Closure(): int $now
     * @param (Closure(int, int): ?array{path: string, name: string, size: int})|null $shelved the file of an entry on the shelf of files
     * @param (Closure(string, string): bool)|null $isAgentOwner whether the user of the channel is an owner of this Mercurius
     */
    public function __construct(
        private readonly PlaceFeedRepository $feed,
        private readonly Closure $download,
        private readonly string $key,
        private readonly ?string $base,
        private readonly Closure $now,
        ?Closure $isAgentOwner = null,
        private readonly ?Closure $shelved = null,
    ) {
        $this->people = new PeopleSigns($key, $isAgentOwner);
    }

    private readonly PeopleSigns $people;

    /**
     * The newest messages of the place in the period, oldest first; before — the entry to page back from.
     *
     * @return array{place: string, entries: list<array<string, mixed>>, before?: int}
     */
    public function page(PeerPlaceAccess $place, ?DateTimeImmutable $since, ?DateTimeImmutable $until, ?int $before, int $limit): array {
        $entries = $this->feed->page($place->messenger, $place->chatId, $place->threadId, $since, $until, $before, min(self::PAGE_MAX, max(1, $limit)));
        $view = ['place' => $place->id, 'entries' => array_map($this->entry(...), $entries)];
        return $entries === [] ? $view : $view + ['before' => $entries[0]->id];
    }

    /**
     * A file of an entry of the place: its bytes, a preview of a picture, a short sound and a link; a string — why not.
     *
     * @return array<string, mixed>|string
     */
    public function file(PeerPlaceAccess $place, int $entryId, int $fileNo): array|string {
        $entry = $this->feed->find($entryId);
        if ($entry === null || $entry->messenger !== $place->messenger || $entry->chatId !== $place->chatId || ($place->threadId !== PeerPlaceAccess::ANY_THREAD && $entry->threadId !== $place->threadId)) {
            return 'no such message in this place (place_read gives the numbers)';
        }
        $file = $entry->files[$fileNo] ?? null;
        if ($file === null) {
            return 'this message has no file with that number';
        }
        $bytes = $this->bytes($entry, $fileNo);
        if ($bytes === null) {
            return 'the file could not be taken: it is gone or bigger than ' . A2a::FILE_MAX . ' bytes';
        }
        $mediaType = A2a::mediaType($file['mime'] ?? '', $file['name']);
        $answer = ['filename' => $file['name'], 'mediaType' => $mediaType, 'size' => strlen($bytes), 'raw' => base64_encode($bytes)];
        $preview = str_starts_with($mediaType, 'image/') || $file['kind'] === 'photo' ? self::preview($bytes) : null;
        if ($preview !== null) {
            $answer['preview'] = base64_encode($preview);
        }
        if (str_starts_with($mediaType, 'audio/') && strlen($bytes) <= self::AUDIO_MAX) {
            $answer['audio'] = $answer['raw'];
        }
        $link = $this->link($entryId, $fileNo);
        return $link === null ? $answer : $answer + $link;
    }

    /**
     * The file a link names, while the link lives.
     *
     * @return array{name: string, mediaType: string, bytes: string}|null
     */
    public function byToken(string $token): ?array {
        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');
        if ($payload === '' || !hash_equals(self::encode(hash_hmac('sha256', $payload, $this->key, true)), $signature)) {
            return null;
        }
        $parts = explode(':', (string) base64_decode(strtr($payload, '-_', '+/'), true));
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1]) || !ctype_digit($parts[2]) || (int) $parts[2] < ($this->now)()) {
            return null;
        }
        $entry = $this->feed->find((int) $parts[0]);
        $file = $entry?->files[(int) $parts[1]] ?? null;
        $bytes = $entry === null || $file === null ? null : $this->bytes($entry, (int) $parts[1]);
        return $file === null || $bytes === null ? null : ['name' => $file['name'], 'mediaType' => A2a::mediaType($file['mime'] ?? '', $file['name']), 'bytes' => $bytes];
    }

    /**
     * A picture made small enough for the model of any client: at most PREVIEW_SIDE points on the long side, JPEG at most
     * PREVIEW_BYTES; null — not a picture this server can read.
     */
    public static function preview(string $bytes): ?string {
        if (!function_exists('imagecreatefromstring') || $bytes === '') {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, (float) self::PREVIEW_SIDE / (float) max($width, $height));
        $small = imagecreatetruecolor(max(1, (int) round((float) $width * $scale)), max(1, (int) round((float) $height * $scale)));
        if ($small === false) {
            return null;
        }
        // a transparent picture gets a white ground, not black
        imagefill($small, 0, 0, (int) imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $image, 0, 0, 0, 0, imagesx($small), imagesy($small), $width, $height);
        foreach ([85, 70, 55, 40] as $quality) {
            ob_start();
            imagejpeg($small, null, $quality);
            $jpeg = (string) ob_get_clean();
            if (strlen($jpeg) <= self::PREVIEW_BYTES) {
                return $jpeg;
            }
        }
        return null;
    }

    private function bytes(PlaceFeedEntry $entry, int $fileNo): ?string {
        $file = $entry->files[$fileNo] ?? null;
        if ($file === null) {
            return null;
        }
        // spec: brief/network.md#чтение-мест-агентами — the shelf, the base, then the messenger: one order before, during and
        //       after big copies leave the base. The caller has asked whose place the entry is of
        $shelved = $this->shelved === null ? null : ($this->shelved)($entry->id, $fileNo);
        if ($shelved !== null && $shelved['size'] <= A2a::FILE_MAX) {
            try {
                return \Amp\File\read($shelved['path']);
            } catch (\Throwable) {
                // it left the shelf just now
            }
        }
        if ($file['kept']) {
            return $this->feed->kept($entry->id, $fileNo);
        }
        return $file['fileId'] === '' ? null : ($this->download)($file['fileId'], A2a::FILE_MAX);
    }

    /** @return array{link: string, expires: string}|null */
    private function link(int $entryId, int $fileNo): ?array {
        if ($this->base === null || $this->base === '') {
            return null;
        }
        $until = ($this->now)() + self::LINK_SECONDS;
        $payload = self::encode($entryId . ':' . $fileNo . ':' . $until);
        return ['link' => rtrim($this->base, '/') . '/files/place/' . $payload . '.' . self::encode(hash_hmac('sha256', $payload, $this->key, true)), 'expires' => gmdate('Y-m-d\TH:i:s\Z', $until)];
    }

    private static function encode(string $bytes): string {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * Who wrote an entry: people are told apart by a steady sign of their number in the messenger (the number itself is
     * not given), an agent of the network by its own number, an owner is marked.
     *
     * spec: brief/network.md#кто-пишет-в-ленте
     *
     * @return array<string, mixed>
     */
    private function author(PlaceFeedEntry $entry): array {
        if ($entry->author === PlaceFeedEntry::BOT) {
            return ['kind' => 'bot'];
        }
        $from = ['kind' => 'person', 'name' => $entry->name];
        // the sign is of a number in one messenger: the messenger is named, so the same person in two messengers is
        // not taken for two visitors; an agent of the network writes over the network, not a messenger
        $messenger = $entry->messenger === A2aFeed::MESSENGER ? [] : ['messenger' => $entry->messenger];
        if ($entry->userId === '') {
            return $from + $messenger;
        }
        $from['id'] = $this->people->of($entry->messenger, $entry->userId);
        $from += $messenger;
        if ($this->people->agentOwner($entry->messenger, $entry->userId)) {
            $from['owner'] = true;
        }
        return $from;
    }

    /** @return array<string, mixed> */
    private function entry(PlaceFeedEntry $entry): array {
        $files = [];
        foreach ($entry->files as $no => $file) {
            $files[] = array_filter(['no' => $no, 'kind' => $file['kind'], 'name' => $file['name'], 'mimeType' => A2a::mediaType($file['mime'] ?? '', $file['name']), 'size' => $file['size'],
                'duration' => $file['duration'], 'width' => $file['width'], 'height' => $file['height']], static fn(mixed $v): bool => $v !== null);
        }
        return array_filter([
            'id' => $entry->id,
            'at' => $entry->at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'from' => $this->author($entry),
            'message' => $entry->messageId,
            // spec: brief/network.md#личка-агента-как-место — the conversation (contextId) of an entry of the private place
            'context' => $entry->messenger === A2aFeed::MESSENGER ? $entry->threadId : null,
            'text' => $entry->text,
            'replyTo' => $entry->replyTo,
            'files' => $files,
        ], static fn(mixed $v): bool => $v !== null && $v !== [] && $v !== '');
    }
}
