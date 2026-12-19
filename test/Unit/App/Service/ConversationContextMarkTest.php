<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\ConversationContext;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении — no mark of the context in the client app */
final class ConversationContextMarkTest extends TestCase {
    public function testTheAppGetsNoMarkTheMessengersDo(): void {
        self::assertSame('🌐 global', ConversationContext::global()->mark('telegram'));
        self::assertSame('🌐 global', ConversationContext::global()->mark());
        self::assertSame('', ConversationContext::global()->mark('ws'));
        self::assertSame('', ConversationContext::personal()->mark('slack'));
    }
}
