<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\SecretCommand;
use PHPUnit\Framework\TestCase;

/** spec: brief/servers.md#команда-секрета-по-контексту */
final class SecretCommandTest extends TestCase {
    public function testTheCommandFollowsTheContextOfTheRun(): void {
        SecretCommand::useProjects(static fn(int $id): ?string => $id === 3 ? 'Отклики' : null);
        self::assertSame('/secret Отклики: HH_TOKEN <значение>', SecretCommand::line('project:3', 'HH_TOKEN'));
        self::assertSame('/secret *: HH_TOKEN <значение>', SecretCommand::line('global', 'HH_TOKEN'));
        self::assertSame('/secret HH_TOKEN <значение>', SecretCommand::line('member:5', 'HH_TOKEN'));
        self::assertSame('/secret HH_TOKEN <значение>', SecretCommand::line(null, 'HH_TOKEN'));
        self::assertSame('/secret <проект>: HH_TOKEN <значение>', SecretCommand::line('project:9', 'HH_TOKEN'), 'a project gone: the place of its name');
        self::assertSame('/secret <имя> <значение>', SecretCommand::line(null, "bad name\n/secret x"), 'a name that is not a name is not copied');
        self::assertStringContainsString('/secret Отклики: HH_TOKEN', SecretCommand::hint('project:3', 'HH_TOKEN'));
    }
}
