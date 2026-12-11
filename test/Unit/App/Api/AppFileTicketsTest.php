<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\AppFileTickets;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#файлы-клиентского-приложения — one-time tickets of the files of the client app */
final class AppFileTicketsTest extends TestCase {
    private float $now = 1000.0;

    private function tickets(): AppFileTickets {
        return new AppFileTickets(fn(): float => $this->now);
    }

    public function testATicketIsRandomUrlSafeAndServesOnce(): void {
        $tickets = $this->tickets();
        $ticket = $tickets->issue(5, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm1');

        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $ticket);
        self::assertNotSame($ticket, $tickets->issue(5, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm1'));
        self::assertSame(['device' => 5, 'member' => 7, 'chat' => 'ws:c1', 'direction' => AppFileTickets::DOWNLOAD, 'file' => 'm1'], self::bare($tickets->take($ticket, AppFileTickets::DOWNLOAD)));
        self::assertNull($tickets->take($ticket, AppFileTickets::DOWNLOAD), 'spent');
    }

    public function testOnlyTheHashIsKept(): void {
        $tickets = $this->tickets();
        $ticket = $tickets->issue(5, 7, 'ws:c1', AppFileTickets::UPLOAD, 'u1');

        self::assertStringNotContainsString($ticket, print_r($tickets, true));
        self::assertStringContainsString(hash('sha256', $ticket), print_r($tickets, true));
    }

    public function testAWrongExpiredOrOtherDirectionTicketIsNothing(): void {
        $tickets = $this->tickets();
        $up = $tickets->issue(5, 7, 'ws:c1', AppFileTickets::UPLOAD, 'u1');
        $old = $tickets->issue(5, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm1');

        self::assertNull($tickets->take($up, AppFileTickets::DOWNLOAD), 'an upload ticket does not download');
        self::assertNull($tickets->take($up, AppFileTickets::UPLOAD), 'and a misused one is spent');
        self::assertNull($tickets->take('', AppFileTickets::DOWNLOAD));
        self::assertNull($tickets->take(str_repeat('A', 43), AppFileTickets::DOWNLOAD));
        self::assertNull($tickets->take('../../etc/passwd', AppFileTickets::DOWNLOAD));
        $this->now += (float) AppFileTickets::TTL + 1.0;
        self::assertNull($tickets->take($old, AppFileTickets::DOWNLOAD), 'expired');
    }

    public function testADeviceHasABoundedNumberOfLiveTicketsTheOldestDropped(): void {
        $tickets = $this->tickets();
        $first = $tickets->issue(5, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm0');
        $other = $tickets->issue(6, 8, 'ws:c1', AppFileTickets::DOWNLOAD, 'm0');
        $last = '';
        for ($i = 1; $i <= AppFileTickets::PER_DEVICE; $i++) {
            $last = $tickets->issue(5, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm' . $i);
        }

        self::assertNull($tickets->take($first, AppFileTickets::DOWNLOAD), 'the oldest of the device is dropped');
        self::assertNotNull($tickets->take($last, AppFileTickets::DOWNLOAD));
        self::assertNotNull($tickets->take($other, AppFileTickets::DOWNLOAD), 'another device keeps its own');
    }

    public function testAMemberHasABoundedNumberOfLiveTicketsOnAllDevices(): void {
        $tickets = $this->tickets();
        $first = $tickets->issue(1, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm0');
        $other = $tickets->issue(1, 8, 'ws:c1', AppFileTickets::DOWNLOAD, 'm0');
        for ($i = 1; $i <= AppFileTickets::PER_MEMBER; $i++) {
            $tickets->issue(100 + $i, 7, 'ws:c1', AppFileTickets::DOWNLOAD, 'm' . $i);
        }

        self::assertNull($tickets->take($first, AppFileTickets::DOWNLOAD), 'the oldest of the member is dropped');
        self::assertNotNull($tickets->take($other, AppFileTickets::DOWNLOAD), 'another member keeps their own');
    }

    /**
     * @param array<string, mixed>|null $entry
     * @return array<string, mixed>|null
     */
    private static function bare(?array $entry): ?array {
        if ($entry !== null) {
            unset($entry['expires']);
        }
        return $entry;
    }

    public function testARevokedDeviceSpendsNoTicket(): void {
        $alive = true;
        $tickets = new AppFileTickets(null, static function (int $device) use (&$alive): bool {
            return $alive;
        });
        $ticket = $tickets->issue(7, 1, 'ws:p1', AppFileTickets::DOWNLOAD, 'f1');
        $alive = false;
        self::assertNull($tickets->take($ticket, AppFileTickets::DOWNLOAD));
    }
}
