<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\SentTexts;
use OpenCCK\Test\Support\InMemorySentTextRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** spec: brief/channels.md#ответ-на-сообщение-агента */
final class SentTextsTest extends TestCase {
    public function testATextIsKeptByEveryPartWithSecretsMasked(): void {
        $store = new InMemorySentTextRepository();
        $texts = new SentTexts($store, new NullLogger());
        $key = 'sk-or-v1-' . str_repeat('a', 40);

        $texts->sent('7', '50', 'ключ ' . $key, ['51']);
        $texts->sent('slack:U7', '1700.1', str_repeat('я', 5000));
        $texts->sent('ws:p7', 'm1', 'в приложении своя история');
        $texts->sent('7', '52', '  ');

        self::assertStringNotContainsString($key, (string) $store->find('telegram', '7', '50'));
        self::assertSame($store->find('telegram', '7', '50'), $store->find('telegram', '7', '51'));
        self::assertSame(SentTexts::TEXT_MAX, max([0, ...array_values(array_map(mb_strlen(...), $store->texts))]));
        self::assertCount(3, $store->texts);
    }
}
