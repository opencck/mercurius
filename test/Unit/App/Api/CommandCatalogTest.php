<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\CommandCatalog;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#управление-из-клиентского-приложения — the hint of the input lists the commands one has */
final class CommandCatalogTest extends TestCase {
    public function testAMemberSeesTheCommandsOfEveryoneAndTheAgentOwnerAll(): void {
        $member = array_column(CommandCatalog::for(false), 'name');
        $owner = array_column(CommandCatalog::for(true), 'name');

        self::assertContains('/new', $member);
        self::assertNotContains('/set', $member);
        self::assertContains('/set', $owner);
        self::assertSame(count(CommandCatalog::COMMANDS), count($owner));
    }

    public function testEachCommandHasArgumentsAndADescription(): void {
        foreach (CommandCatalog::for(true) as $command) {
            self::assertMatchesRegularExpression('~^/[a-z]+$~', $command['name']);
            self::assertNotSame('', $command['about']);
            self::assertStringStartsNotWith('command.', $command['about'], 'a text for ' . $command['name']);
        }
    }

    /** every command the chat service answers is in the catalog: a new command without a hint is caught here */
    public function testEveryCommandOfTheChatServiceIsListed(): void {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/App/Service/ChatService.php');
        preg_match_all("~'/([a-z_]+)'~", $source, $m);
        $renamed = ['permissions', 'aliases', 'dream'];
        foreach (array_unique($m[1]) as $name) {
            if (!in_array($name, $renamed, true)) {
                self::assertArrayHasKey($name, CommandCatalog::COMMANDS, '/' . $name . ' is not in the catalog');
            }
        }
    }
}
