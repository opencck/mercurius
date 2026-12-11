<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use Mercurius\Device\DeviceKey;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * Sign-in of the client app through the bot. The device, holding its key, asks for a request: it gets a secret to
 * poll with, a link to the bot and two digits to show. The member opens the link in Telegram; the bot shows what
 * device asks (its own words), from which address and when, and asks to pick the device's number among five — a
 * link or QR forwarded to a victim is refused by a wrong pick or «No». The agent owner, whose device gets in at once,
 * types the number instead of picking it. A wrong number or «No» pauses sign-in through the bot for the member for
 * 15 minutes, so a forwarded link cannot be followed by the next one until a guess hits. The right number gives the
 * device a one-time code of a desktop client bound to its key; then the device enters over /connect/ws as with any
 * code. Requests live in memory: a restart only makes the device start again.
 *
 * spec: brief/client-app.md#вход-в-клиентское-приложение
 * ref: references/hermes-agent/gateway/pairing.py@e96221fa:L29-L37 — short-lived pairing codes, a rate limit and a
 *      cap on pending ones; here a person confirms by picking the number the device shows, not by typing a code
 */
final class BotLogin implements CallbackHandler {
    public const PREFIX = 'bl';
    public const SOURCE = 'bot';
    public const TTL = 600;
    /** requests alive at once; the oldest is dropped */
    public const MAX_LIVE = 1000;
    /** seconds sign-in through the bot stays paused for a member after a refused request */
    public const PAUSE = 900;
    /** numbers on the card, the device's one among them */
    public const CHOICES = 5;
    private const MAX_BODY = 4096;
    private const START_PER_ADDRESS = 10;
    private const POLL_PER_ADDRESS = 60;
    private const OPEN_PER_PERSON = 10;
    private const DEVICE_MAX = 64;
    private const DATA = '/^bl:([A-Za-z0-9_-]{11}):(\d{2}|x)$/';
    private const MAX_PAUSED = 10_000;

    /**
     * @var array<string, array{token: string, card: string, fingerprint: string, device: string, address: string,
     *      digits: int, choices: list<int>, created: int, state: string, opener: ?string, member: ?int, chat: ?string,
     *      code: ?string, owner: bool, typed: bool}> by the SHA-256 of the request secret
     */
    private array $requests = [];
    /** @var array<int, int> member id => until when sign-in through the bot is paused for them */
    private array $paused = [];
    /** @var array<string, string> link token => request hash */
    private array $byToken = [];
    /** @var array<string, string> card id => request hash */
    private array $byCard = [];
    private LoginLimits $limits;

    /**
     * @param Closure(): int $now
     */
    public function __construct(
        private ?string $botUsername,
        private readonly MemberRepository $members,
        private readonly EnrollCode $codes,
        private readonly Messenger $messenger,
        /** the fingerprint of the server's device key: the device pins it */
        private readonly string $instanceKey,
        private readonly Closure $now,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {
        $this->limits = new LoginLimits();
    }

    /** The bot's name learned later: Telegram was out of reach at start. */
    public function knowBotName(string $username): void {
        if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $username) === 1) {
            $this->botUsername = $username;
        }
    }

    /**
     * POST /web/login/start {key, device?} → {request, link, digits}.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function start(string $body, string $address): array {
        $now = ($this->now)();
        if (!$this->limits->allowed('s:' . LoginLimits::network($address), self::START_PER_ADDRESS, $now)) {
            return [429, ['error' => 'too_many']];
        }
        $request = self::json($body);
        $key = $request['key'] ?? null;
        $device = $request['device'] ?? '';
        if ($request === null || !is_string($key) || strlen($key) > 1000 || !is_string($device) || strlen($device) > 1024) {
            return [400, ['error' => 'bad_request']];
        }
        $fingerprint = DeviceKey::fingerprintOf($key);
        if ($fingerprint === null) {
            return [400, ['error' => 'bad_key']];
        }
        if ($this->botUsername === null) {
            return [503, ['error' => 'unavailable']];
        }
        $this->forgetOld($now);
        // full: new requests wait, the live ones of other people are not pushed out
        if (count($this->requests) >= self::MAX_LIVE) {
            return [503, ['error' => 'busy']];
        }
        $secret = self::random(32);
        $token = self::random(16);
        $card = self::random(8);
        $digits = random_int(10, 99);
        $hash = hash('sha256', $secret);
        $this->requests[$hash] = [
            'token' => $token, 'card' => $card, 'fingerprint' => $fingerprint, 'device' => self::device($device),
            'address' => self::address($address), 'digits' => $digits, 'choices' => [], 'created' => $now, 'state' => 'waiting',
            'opener' => null, 'member' => null, 'chat' => null, 'code' => null, 'owner' => false, 'typed' => false,
        ];
        $this->byToken[$token] = $hash;
        $this->byCard[$card] = $hash;
        return [200, ['request' => $secret, 'link' => 'https://t.me/' . $this->botUsername . '?start=login_' . $token, 'digits' => $digits]];
    }

    /**
     * POST /web/login/poll {request} → {state: waiting|refused|expired} or {state: ready, code, server_key, owner}; the
     * code is given once.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function poll(string $body, string $address): array {
        $now = ($this->now)();
        if (!$this->limits->allowed('p:' . LoginLimits::network($address), self::POLL_PER_ADDRESS, $now)) {
            return [429, ['error' => 'too_many']];
        }
        $secret = self::json($body)['request'] ?? null;
        if (!is_string($secret) || preg_match('/^[A-Za-z0-9_-]{43}$/', $secret) !== 1) {
            return [400, ['error' => 'bad_request']];
        }
        $this->forgetOld($now);
        $hash = hash('sha256', $secret);
        $request = $this->requests[$hash] ?? null;
        if ($request === null) {
            return [200, ['state' => 'expired']];
        }
        if ($request['state'] === 'ready' && $request['code'] !== null) {
            $this->drop($hash);
            return [200, ['state' => 'ready', 'code' => $request['code'], 'server_key' => $this->instanceKey, 'owner' => $request['owner']]];
        }
        return [200, ['state' => $request['state'] === 'refused' ? 'refused' : 'waiting']];
    }

    /** The token of a `/start login_<token>` message, null for any other text. */
    public static function token(string $text): ?string {
        return preg_match('~^/start(?:@\w+)?\s+login_([A-Za-z0-9_-]{22})\s*$~', trim($text), $m) === 1 ? $m[1] : null;
    }

    /**
     * A known active member opened the link in a private chat: the card with the numbers. The first account to open a
     * request holds it; nobody else may open or decide it.
     */
    public function opened(IncomingMessage $message, Member $member): void {
        $now = ($this->now)();
        $token = self::token($message->text);
        $this->forgetOld($now);
        $hash = $token === null ? null : ($this->byToken[$token] ?? null);
        $request = $hash === null ? null : ($this->requests[$hash] ?? null);
        if ($hash === null || $request === null) {
            $this->reply($message, t('login.expired'));
            return;
        }
        $account = $message->messenger . ':' . $message->userId;
        if (!$this->limits->allowed('o:' . $account, self::OPEN_PER_PERSON, $now)) {
            return;
        }
        if ($member->type !== MemberType::Human || $member->status !== MemberStatus::Active) {
            $this->reply($message, t('login.expired'));
            return;
        }
        if ($request['opener'] !== null && $request['opener'] !== $account) {
            $this->logger->notice('Sign-in request opened by a second account', ['member' => $member->id]);
            $this->reply($message, t('login.taken'));
            return;
        }
        if ($request['state'] !== 'waiting') {
            $this->reply($message, t('login.decided'));
            return;
        }
        if (($this->paused[$member->id] ?? 0) > $now) {
            $this->reply($message, t('login.paused'));
            return;
        }
        if ($request['choices'] === []) {
            $request['choices'] = self::choices($request['digits']);
        }
        $request['opener'] = $account;
        $request['member'] = $member->id;
        $request['chat'] = $message->chatId;
        // the agent owner's device gets in without approval: a pick among buttons is too easy to guess there
        $request['typed'] = $member->isAgentOwner();
        $this->requests[$hash] = $request;
        $numbers = array_map(static fn(int $n): Button => new Button((string) $n, sprintf('%s:%s:%02d', self::PREFIX, $request['card'], $n)), $request['choices']);
        $text = sprintf(
            t($request['typed'] ? 'login.card_typed' : 'login.card'),
            $request['device'] === '' ? t('login.device_unknown') : $request['device'],
            $request['address'],
            gmdate('Y-m-d H:i', $request['created']) . ' UTC',
        );
        $no = [new Button(t('login.no'), sprintf('%s:%s:x', self::PREFIX, $request['card']))];
        $sent = $this->messenger->send(new OutgoingMessage($message->chatId, $text, disableLinkPreview: true, buttons: $request['typed'] ? [$no] : [$numbers, $no]));
        if (!$sent->success) {
            $this->logger->warning('Sign-in card was not delivered', ['member' => $member->id]);
        }
    }

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match(self::DATA, $callback->data, $match) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $now = ($this->now)();
        $this->forgetOld($now);
        $hash = $this->byCard[$match[1]] ?? null;
        $request = $hash === null ? null : ($this->requests[$hash] ?? null);
        if ($hash === null || $request === null) {
            $this->messenger->answerCallback($callback->callbackId, t('login.expired'), true);
            return;
        }
        // only the account that opened the link decides: not another member, not the agent owner
        if ($request['opener'] !== $callback->messenger . ':' . $callback->userId) {
            $this->messenger->answerCallback($callback->callbackId, t('login.not_yours'), true);
            return;
        }
        if ($request['state'] !== 'waiting') {
            $this->messenger->answerCallback($callback->callbackId, t('login.decided'));
            return;
        }
        // a typed card has no number buttons: data naming a number is not taken from it
        if ($request['typed'] && $match[2] !== 'x') {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $outcome = $this->decide($hash, $match[2] === 'x' ? null : (int) $match[2], $now);
        $this->messenger->answerCallback($callback->callbackId, mb_substr($outcome, 0, 190));
        if ($callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, $outcome);
        }
    }

    /**
     * The agent owner's answer to a typed card: two digits in the private chat where the card waits, from the account
     * that opened it, while the request lives. Any other text is not an answer and goes on.
     */
    public function answered(IncomingMessage $message): bool {
        if (!$message->isPrivateChat || preg_match('/^\s*(\d{2})\s*$/', $message->text, $m) !== 1) {
            return false;
        }
        $now = ($this->now)();
        $this->forgetOld($now);
        $account = $message->messenger . ':' . $message->userId;
        foreach ($this->requests as $hash => $request) {
            if ($request['typed'] && $request['state'] === 'waiting' && $request['opener'] === $account && $request['chat'] === $message->chatId) {
                $this->reply($message, $this->decide($hash, (int) $m[1], $now));
                return true;
            }
        }
        return false;
    }

    /** One decision per request: the state leaves "waiting" before anything that may suspend. */
    private function decide(string $hash, ?int $number, int $now): string {
        $request = $this->requests[$hash];
        // a paused member decides nothing: cards opened before the pause are refused too, so a batch of forwarded
        // links is not a batch of guesses
        if ($request['member'] !== null && ($this->paused[$request['member']] ?? 0) > $now) {
            $this->requests[$hash]['state'] = 'refused';
            return t('login.paused');
        }
        $right = $number !== null && $number === $request['digits'];
        $this->requests[$hash]['state'] = $right ? 'deciding' : 'refused';
        if ($right) {
            [$approved, $outcome] = $this->approve($hash);
        } else {
            [$approved, $outcome] = [false, t($number === null ? 'login.refused' : 'login.wrong')];
            $this->pause($request['member'], $request['chat'], $now);
        }
        $this->logger->info('Sign-in request decided', ['member' => $request['member'], 'approved' => $approved]);
        return $outcome;
    }

    /**
     * A refused request pauses sign-in through the bot for its member, and the member hears of it where the card was.
     */
    private function pause(?int $member, ?string $chat, int $now): void {
        if ($member === null) {
            return;
        }
        unset($this->paused[$member]);
        $this->paused[$member] = $now + self::PAUSE;
        foreach ($this->requests as $hash => $other) {
            if ($other['member'] === $member && $other['state'] === 'waiting') {
                $this->requests[$hash]['state'] = 'refused';
            }
        }
        foreach ($this->paused as $held => $until) {
            if ($until > $now && count($this->paused) <= self::MAX_PAUSED) {
                break;
            }
            unset($this->paused[$held]);
        }
        if ($chat !== null) {
            $this->messenger->send(new OutgoingMessage($chat, t('login.paused_notice'), disableLinkPreview: true));
        }
    }

    /**
     * The right number: a code bound to the device's key, for the member who opened the link.
     *
     * @return array{0: bool, 1: string} whether the code was issued, and the outcome for the card
     */
    private function approve(string $hash): array {
        $request = $this->requests[$hash];
        $member = $request['member'] === null ? null : $this->members->find($request['member']);
        if ($member === null || $member->type !== MemberType::Human || $member->status !== MemberStatus::Active) {
            $this->setState($hash, 'refused');
            return [false, t('login.refused')];
        }
        try {
            $code = $this->codes->issue($member->id, null, $request['chat'] ?? 'ws:p' . $member->id, null, Machine::TYPE_CHAT, $request['fingerprint'], self::SOURCE);
        } catch (\OverflowException) {
            $this->setState($hash, 'refused');
            return [false, t('login.too_many')];
        }
        if (!isset($this->requests[$hash])) {
            // dropped while the code was written: the device will not come for it
            return [false, t('login.expired')];
        }
        $this->requests[$hash]['state'] = 'ready';
        $this->requests[$hash]['code'] = $code;
        $this->requests[$hash]['owner'] = $member->isAgentOwner();
        $this->logger->info('Bot sign-in code issued', ['member' => $member->id, 'device' => $request['fingerprint']]);
        return [true, t('login.approved')];
    }

    private function setState(string $hash, string $state): void {
        if (isset($this->requests[$hash])) {
            $this->requests[$hash]['state'] = $state;
        }
    }

    /** @return list<int> the device's number and other two-digit numbers, shuffled */
    private static function choices(int $digits): array {
        $choices = [$digits];
        while (count($choices) < self::CHOICES) {
            $n = random_int(10, 99);
            if (!in_array($n, $choices, true)) {
                $choices[] = $n;
            }
        }
        shuffle($choices);
        return $choices;
    }

    private function reply(IncomingMessage $message, string $text): void {
        $this->messenger->send(new OutgoingMessage($message->chatId, $text, disableLinkPreview: true));
    }

    private function forgetOld(int $now): void {
        foreach ($this->requests as $hash => $request) {
            if ($request['created'] > $now - self::TTL) {
                // requests are kept in the order they came: the rest are younger
                break;
            }
            $this->drop($hash);
        }
    }

    private function drop(string $hash): void {
        $request = $this->requests[$hash] ?? null;
        if ($request !== null) {
            unset($this->byToken[$request['token']], $this->byCard[$request['card']], $this->requests[$hash]);
        }
    }

    /**
     * What the device says about itself: letters, digits, spaces and `._-()` only, at most 64 characters — no link, no
     * mention and no markup can be made of it.
     */
    private static function device(string $text): string {
        $spaced = preg_replace('/[\p{C}\p{Z}\s]+/u', ' ', $text);
        $clean = $spaced === null ? null : preg_replace('/[^\p{L}\p{N} ._()\-]+/u', '', $spaced);
        $single = $clean === null ? null : preg_replace('/ {2,}/', ' ', $clean);
        return $single === null ? '' : mb_substr(trim($single), 0, self::DEVICE_MAX);
    }

    /** The address the request came from: the characters of an IPv4 or IPv6 address only. */
    private static function address(string $address): string {
        return substr((string) preg_replace('/[^0-9A-Fa-f.:]/', '', $address), 0, 45);
    }

    /** @return array<array-key, mixed>|null */
    private static function json(string $body): ?array {
        if (strlen($body) > self::MAX_BODY) {
            return null;
        }
        try {
            /** @var mixed $data */
            $data = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($data) ? $data : null;
    }

    /** @param positive-int $bytes */
    private static function random(int $bytes): string {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
