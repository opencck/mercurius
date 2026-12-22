<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use OpenCCK\App\Machine\MachinePaths;
use PHPUnit\Framework\TestCase;

/** spec: brief/connections.md#файлы-машины — secrets wait for the card (Б25); autostart and system folders are "never" (Б26) */
final class MachinePathsTest extends TestCase {
    /** @return iterable<string, array{string}> */
    public static function secrets(): iterable {
        yield '/home/u/.ssh/id_rsa' => ['/home/u/.ssh/id_rsa'];
        yield '/home/u/.ssh' => ['/home/u/.ssh'];
        yield '/home/u/.aws/credentials' => ['/home/u/.aws/credentials'];
        yield '/home/u/.docker/config.json' => ['/home/u/.docker/config.json'];
        yield '/home/u/.git-credentials' => ['/home/u/.git-credentials'];
        yield '/home/u/project/.env' => ['/home/u/project/.env'];
        yield '/home/u/certs/server.KEY' => ['/home/u/certs/server.KEY'];
        yield 'C:\\Users\\u\\AppData\\Local\\Google\\Chrome\\User Data\\Default\\Login Data' => ['C:\\Users\\u\\AppData\\Local\\Google\\Chrome\\User Data\\Default\\Login Data'];
        yield 'C:\\Users\\u\\Documents\\db.kdbx' => ['C:\\Users\\u\\Documents\\db.kdbx'];
        yield 'C:\\Users\\u\\AppData\\Roaming\\Microsoft\\Credentials\\ABC' => ['C:\\Users\\u\\AppData\\Roaming\\Microsoft\\Credentials\\ABC'];
        yield 'C:\\Windows\\System32\\config\\SAM' => ['C:\\Windows\\System32\\config\\SAM'];
        yield '/etc/shadow' => ['/etc/shadow'];
        yield '/home/u/.docker/./config.json' => ['/home/u/.docker/./config.json'];
        yield '/home/u/.config/./gh/hosts.yml' => ['/home/u/.config/./gh/hosts.yml'];
        yield 'C:\Users\u\proj\.env.' => ['C:\Users\u\proj\.env.'];
        yield 'C:\Users\u\proj\server.key ' => ['C:\Users\u\proj\server.key '];
        yield 'C:\Users\u\proj\.env::$DATA' => ['C:\Users\u\proj\.env::$DATA'];
        yield 'C:\Users\u\AppData\Local\Google\Chrome\USERDA~1\Default\LOGIND~1' => ['C:\Users\u\AppData\Local\Google\Chrome\USERDA~1\Default\LOGIND~1'];
    }

    /** @dataProvider secrets */
    public function testPlacesOfSecrets(string $path): void {
        self::assertTrue(MachinePaths::secret($path), $path);
    }

    /** @return iterable<string, array{string}> */
    public static function ordinary(): iterable {
        yield '/home/u/report.pdf' => ['/home/u/report.pdf'];
        yield '/home/u/.environment-notes.txt' => ['/home/u/.environment-notes.txt'];
        yield 'C:\\Users\\u\\Desktop\\keys.txt' => ['C:\\Users\\u\\Desktop\\keys.txt'];
        yield 'C:\\Work\\cookies-recipe.md' => ['C:\\Work\\cookies-recipe.md'];
    }

    /** @dataProvider ordinary */
    public function testOrdinaryFiles(string $path): void {
        self::assertFalse(MachinePaths::secret($path), $path);
        self::assertNull(MachinePaths::never($path), $path);
    }

    /** @return iterable<string, array{string}> */
    public static function nevers(): iterable {
        yield '/home/u/.ssh/authorized_keys' => ['/home/u/.ssh/authorized_keys'];
        yield '/home/u/.bashrc' => ['/home/u/.bashrc'];
        yield '/home/u/.profile' => ['/home/u/.profile'];
        yield '/home/u/.config/autostart/x.desktop' => ['/home/u/.config/autostart/x.desktop'];
        yield '/Users/u/Library/LaunchAgents/x.plist' => ['/Users/u/Library/LaunchAgents/x.plist'];
        yield '/etc/cron.d/x' => ['/etc/cron.d/x'];
        yield '/usr/local/bin/tool' => ['/usr/local/bin/tool'];
        yield 'C:\\Windows\\System32\\drivers\\etc\\hosts' => ['C:\\Windows\\System32\\drivers\\etc\\hosts'];
        yield 'c:/program files/app/app.exe' => ['c:/program files/app/app.exe'];
        yield 'C:\\Users\\u\\AppData\\Roaming\\Microsoft\\Windows\\Start Menu\\Programs\\Startup\\x.lnk' => ['C:\\Users\\u\\AppData\\Roaming\\Microsoft\\Windows\\Start Menu\\Programs\\Startup\\x.lnk'];
        yield 'C:\\Users\\u\\Documents\\WindowsPowerShell\\Microsoft.PowerShell_profile.ps1' => ['C:\\Users\\u\\Documents\\WindowsPowerShell\\Microsoft.PowerShell_profile.ps1'];
        yield '/home/u/.local/bin/ls' => ['/home/u/.local/bin/ls'];
        yield '/home/u/.config/./autostart/x.desktop' => ['/home/u/.config/./autostart/x.desktop'];
        yield '/home/u/.local/./bin/x' => ['/home/u/.local/./bin/x'];
        yield 'C:\Users\u\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup.\evil.bat' => ['C:\Users\u\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup.\evil.bat'];
        yield 'C:\Users\u\AppData\Roaming\Microsoft\Windows\STARTM~1\x.bat' => ['C:\Users\u\AppData\Roaming\Microsoft\Windows\STARTM~1\x.bat'];
        yield 'C:\Users\u\.bashrc:x' => ['C:\Users\u\.bashrc:x'];
    }

    /** @dataProvider nevers */
    public function testPlacesAProgramStartsFrom(string $path): void {
        self::assertNotNull(MachinePaths::never($path), $path);
    }

    /** spec: brief/skills-mcp.md#запись-скиллов-на-машину — places of instructions have a grant of their own, not "never" */
    public function testPlacesOfInstructions(): void {
        self::assertSame('hooks', MachinePaths::instructions('/home/u/repo/.git/hooks/pre-commit'));
        self::assertNull(MachinePaths::never('/home/u/repo/.git/hooks/pre-commit'), 'a hook is asked apart, not refused for good');
        self::assertSame('skills', MachinePaths::instructions('C:\\Users\\u\\game\\.mercurius\\skills\\lint\\SKILL.md'));
        self::assertSame('skills', MachinePaths::instructions('/w/.Mercurius/./skills/x'));
        self::assertNull(MachinePaths::instructions('/w/.mercurius/notes.md'));
        self::assertSame('skills', MachinePaths::instructionsIn('Set-Content .mercurius\\skills\\lint\\SKILL.md x'));
        self::assertSame('hooks', MachinePaths::instructionsIn('cp x .git/hooks/pre-push'));
        self::assertNull(MachinePaths::instructionsIn('npm run build'));
        // spec: brief/skills-mcp.md#запись-агентом — .mcp.json of a folder names programs that run on the machine
        self::assertSame('mcp', MachinePaths::instructions('C:\\Users\\u\\game\\.mcp.json'));
        self::assertSame('mcp', MachinePaths::instructions('/w/.MCP.json'));
        self::assertNull(MachinePaths::instructions('/w/mcp.json'));
        self::assertSame('mcp', MachinePaths::instructionsIn('echo {} > .mcp.json'));
        self::assertSame('mcp', MachinePaths::instructionsIn('Move-Item x ".mcp" + ".json"'), 'a name put together counts');
    }
}
