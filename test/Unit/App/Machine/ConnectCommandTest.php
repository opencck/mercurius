<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use OpenCCK\App\Machine\ConnectCommand;
use OpenCCK\App\Machine\ConnectRelease;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/connections.md#регистрация-машины — the command downloads, checks the hash, then runs; nothing from a pipe
 */
final class ConnectCommandTest extends TestCase {
    private const SERVER = 'https://agent.example';
    private const KEY = 'SHA256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const CODE = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const COMMIT = '84e5892aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private static function release(?string $version = null): ConnectRelease {
        return new ConnectRelease(self::COMMIT, $version, $version === null ? [] : [
            'linux-amd64' => str_repeat('a', 64),
            'darwin-arm64' => str_repeat('b', 64),
            'windows-amd64' => str_repeat('c', 64),
        ]);
    }

    public function testWithoutAReleaseTheClientIsBuiltFromTheSourceOfThisVersion(): void {
        $cmd = ConnectCommand::for('linux', 'amd64', self::SERVER, self::KEY, self::CODE, self::release());

        self::assertSame("go install github.com/opencck/mercurius-connect/cmd/mercurius-connect@" . self::COMMIT . " && \"$(go env GOPATH)/bin/mercurius-connect\" join --server 'https://agent.example' --server-key '" . self::KEY . "' --code '" . self::CODE . "'", $cmd);
        $win = ConnectCommand::for('windows', 'amd64', self::SERVER, self::KEY, self::CODE, self::release());
        self::assertStringStartsWith('go install github.com/opencck/mercurius-connect/cmd/mercurius-connect@' . self::COMMIT . '; if ($?) { & "$(go env GOPATH)\bin\mercurius-connect.exe" join', $win);
    }

    public function testLinuxDownloadsChecksAndRuns(): void {
        $cmd = ConnectCommand::for('linux', 'amd64', self::SERVER, self::KEY, self::CODE, self::release('v0.1.0'));

        self::assertSame(
            "curl -fsSLo mercurius-connect 'https://github.com/opencck/mercurius-connect/releases/download/v0.1.0/mercurius-connect-linux-amd64'"
            . " && echo '" . str_repeat('a', 64) . "  mercurius-connect' | sha256sum -c -"
            . " && chmod +x mercurius-connect"
            . " && ./mercurius-connect join --server 'https://agent.example' --server-key '" . self::KEY . "' --code '" . self::CODE . "'",
            $cmd,
        );
    }

    public function testMacUsesShasum(): void {
        $cmd = ConnectCommand::for('macos', 'arm64', self::SERVER, self::KEY, self::CODE, self::release('v0.1.0'));

        self::assertStringContainsString('mercurius-connect-darwin-arm64', $cmd);
        self::assertStringContainsString("| shasum -a 256 -c -", $cmd);
    }

    public function testWindowsComparesTheHashWithoutInvokeExpression(): void {
        $cmd = ConnectCommand::for('windows', 'amd64', self::SERVER, self::KEY, self::CODE, self::release('v0.1.0'));

        self::assertStringContainsString("Invoke-WebRequest -Uri 'https://github.com/opencck/mercurius-connect/releases/download/v0.1.0/mercurius-connect-windows-amd64.exe' -OutFile mercurius-connect.exe", $cmd);
        self::assertStringContainsString("(Get-FileHash mercurius-connect.exe -Algorithm SHA256).Hash -ne '" . strtoupper(str_repeat('c', 64)) . "'", $cmd);
        self::assertStringContainsString(".\\mercurius-connect.exe join --server 'https://agent.example'", $cmd);
        self::assertStringNotContainsStringIgnoringCase('iex', $cmd);
        self::assertStringNotContainsStringIgnoringCase('Invoke-Expression', $cmd);
    }

    public function testTheRightsOfAnAdministratorAreAskedForOnWindowsOnly(): void {
        self::assertSame(' --admin --screen --watch', ConnectCommand::flags('windows', true, false, true));
        self::assertSame(' --audio --listen --audio-system', ConnectCommand::flags('linux', false, true, true));
        self::assertSame('', ConnectCommand::flags('macos', false, false, true));
    }

    public function testATargetWithoutAHashFallsBackToTheSource(): void {
        $cmd = ConnectCommand::for('linux', 'arm64', self::SERVER, self::KEY, self::CODE, self::release('v0.1.0'));

        self::assertStringStartsWith('go install ', $cmd);
    }

    public function testOnlyTheExpectedValuesGetIn(): void {
        $this->expectException(\InvalidArgumentException::class);
        ConnectCommand::for('linux', 'amd64', "https://a.example/'; rm -rf ~; '", self::KEY, self::CODE, self::release());
    }

    public function testTheReleaseFileIsRead(): void {
        $file = tempnam(sys_get_temp_dir(), 'release');
        self::assertIsString($file);
        file_put_contents($file, json_encode(['commit' => self::COMMIT, 'version' => 'v0.1.0', 'sha256' => ['linux-amd64' => str_repeat('a', 64), 'bad' => 'x']], JSON_THROW_ON_ERROR));
        try {
            $r = ConnectRelease::fromFile($file);
            self::assertNotNull($r);
            self::assertSame([self::COMMIT, 'v0.1.0', ['linux-amd64' => str_repeat('a', 64)]], [$r->commit, $r->version, $r->sha256]);
        } finally {
            unlink($file);
        }
        self::assertNull(ConnectRelease::fromFile('/nonexistent/connect.json'));
    }

    public function testAMachineIsToldTheReleaseOfItsSystem(): void {
        $r = new ConnectRelease('abcdef1', 'v1.2.0', ['windows-amd64' => str_repeat('a', 64)]);
        self::assertSame(['version' => 'v1.2.0', 'sha256' => str_repeat('a', 64)], $r->forTarget('windows', 'amd64'));
        self::assertNull($r->forTarget('linux', 'arm64'), 'no binary for that system');
        self::assertNull((new ConnectRelease('abcdef1', null, []))->forTarget('windows', 'amd64'), 'nothing published');
    }

    /**
     * The desktop client carries the machine client of the release pinned here: its own copy of the pin (it is built in
     * its own repository) must be this one.
     *
     * spec: brief/client-app.md#доступ-агента-к-устройству-из-клиента
     */
    public function testTheDesktopClientCarriesThePinnedRelease(): void {
        $root = dirname(__DIR__, 4);
        $copy = $root . '/clients/desktop/connect.json';
        if (!is_file($copy)) {
            self::markTestSkipped('clients/desktop is not checked out');
        }
        self::assertSame(
            json_decode((string) file_get_contents($root . '/clients/connect.json'), true),
            json_decode((string) file_get_contents($copy), true),
            'clients/desktop/connect.json differs from clients/connect.json',
        );
    }

    /**
     * The companion of local dictation the desktop client carries: its pin there is the one here.
     * spec: brief/client-app.md#локальная-диктовка
     */
    public function testTheDesktopClientCarriesThePinnedCompanion(): void {
        $root = dirname(__DIR__, 4);
        $copy = $root . '/clients/desktop/tinyasr.json';
        if (!is_file($copy)) {
            self::markTestSkipped('clients/desktop is not checked out');
        }
        $pin = json_decode((string) file_get_contents($root . '/clients/tinyasr.json'), true);
        self::assertSame($pin, json_decode((string) file_get_contents($copy), true), 'clients/desktop/tinyasr.json differs from clients/tinyasr.json');
        self::assertIsArray($pin);
        $model = $pin['model'] ?? null;
        self::assertIsArray($model);
        $commit = $model['commit'] ?? null;
        self::assertIsString($commit);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $commit, 'the model of a pinned commit of tinyasr');
    }
}
