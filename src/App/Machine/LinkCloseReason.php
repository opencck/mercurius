<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Device\Session;

/**
 * Why the connection of a device ended, as this side knows it: a word of a closed list for the log of the app. Nothing of
 * it goes to the device.
 *
 * spec: brief/connections.md#причина-потери-связи
 */
enum LinkCloseReason: string {
    /** the device closed it */
    case Peer = 'peer';
    /** it ended without a goodbye */
    case Gone = 'gone';
    /** the pings of the server were not answered */
    case Ping = 'ping';
    /** a new entrance of the same key took the place */
    case Displaced = 'displaced';
    case WriteFailed = 'write_failed';
    /** the device did not take what was sent in time */
    case WriteTimeout = 'write_timeout';
    case Protocol = 'protocol';
    /** a person disconnected the machine */
    case Revoked = 'revoked';
    /** nobody serves it here */
    case Unserved = 'unserved';
    case Shutdown = 'shutdown';
    /** this side closed it and named no reason */
    case Closed = 'closed';
    case Unknown = 'unknown';

    /**
     * @param string|null $cause the word of the session
     * @param int|null $code the code of the socket; null — it is open still
     * @param bool $byPeer the socket was closed by the device
     */
    public static function of(?string $cause, ?int $code, bool $byPeer, bool $sendTimedOut): self {
        $own = match ($cause) {
            'displaced' => self::Displaced,
            'revoked' => self::Revoked,
            'unserved' => self::Unserved,
            Session::END_PROTOCOL => self::Protocol,
            Session::END_CLOSED => self::Closed,
            default => null,
        };
        return match (true) {
            $own !== null => $own,
            $sendTimedOut => self::WriteTimeout,
            !$byPeer && $code === 1008 => self::Ping,
            !$byPeer && $code === 1001 => self::Shutdown,
            !$byPeer && $code === 4002 => self::Protocol,
            $code === 1006 => self::Gone,
            $cause === Session::END_WRITE => self::WriteFailed,
            $byPeer => self::Peer,
            default => self::Unknown,
        };
    }

    /** Whose doing it was. */
    public function by(): string {
        return in_array($this, [self::Peer, self::Gone], true) ? 'peer' : 'server';
    }
}
