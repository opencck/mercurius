<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

/**
 * The command a person runs on the machine: it downloads the client of this instance's release, checks its SHA-256
 * and only then runs it with the server, the server's key and the code. Nothing is run from a pipe, PowerShell
 * included (no Invoke-Expression). Before a release exists, the client is built from the source of the exact
 * commit; Go checks the module against its checksum database.
 *
 * spec: brief/connections.md#регистрация-машины
 */
final class ConnectCommand {
    private const REPO = 'github.com/opencck/mercurius-connect';

    /**
     * `$screen`, `$audio` — the flags --screen and --audio: the person sees them in the command and runs it or not
     * (spec: brief/connections.md#экран-и-ввод, brief/connections.md#звук-с-машины).
     *
     * @throws \InvalidArgumentException a value that is not what it should be: nothing unexpected reaches a shell
     */
    public static function for(string $os, string $arch, string $server, string $instanceKey, string $code, ConnectRelease $release, bool $screen = false, bool $audio = false): string {
        if (!in_array($os, ['linux', 'macos', 'windows'], true) || !in_array($arch, ['amd64', 'arm64'], true)
            || preg_match('#^https?://[A-Za-z0-9.\-:\[\]]+(/[A-Za-z0-9._~/\-]*)?$#', $server) !== 1
            || preg_match('/^SHA256:[0-9a-f]{64}$/', $instanceKey) !== 1
            || preg_match('/^[A-Z2-7]{32}$/', $code) !== 1) {
            throw new \InvalidArgumentException('connect command: unexpected value');
        }
        $join = sprintf("join --server '%s' --server-key '%s' --code '%s'", $server, $instanceKey, $code) . ($screen ? ' --screen' : '') . ($audio ? ' --audio' : '');
        $target = ($os === 'macos' ? 'darwin' : $os) . '-' . $arch;
        $sum = $release->sha256[$target] ?? null;
        if ($release->version === null || $sum === null) {
            $install = sprintf('go install %s/cmd/mercurius-connect@%s', self::REPO, $release->commit);
            // go install puts the binary into GOPATH/bin, which a fresh Go install does not add to PATH: run it by its path
            return $os === 'windows'
                ? sprintf('%s; if ($?) { & "$(go env GOPATH)\\bin\\mercurius-connect.exe" %s }', $install, $join)
                : sprintf('%s && "$(go env GOPATH)/bin/mercurius-connect" %s', $install, $join);
        }
        $url = sprintf('https://%s/releases/download/%s/mercurius-connect-%s%s', self::REPO, $release->version, $target, $os === 'windows' ? '.exe' : '');
        if ($os === 'windows') {
            return sprintf(
                "Invoke-WebRequest -Uri '%s' -OutFile mercurius-connect.exe; if ((Get-FileHash mercurius-connect.exe -Algorithm SHA256).Hash -ne '%s') { throw 'checksum mismatch' }; .\\mercurius-connect.exe %s",
                $url,
                strtoupper($sum),
                $join,
            );
        }
        return sprintf(
            "curl -fsSLo mercurius-connect '%s' && echo '%s  mercurius-connect' | %s && chmod +x mercurius-connect && ./mercurius-connect %s",
            $url,
            $sum,
            $os === 'macos' ? 'shasum -a 256 -c -' : 'sha256sum -c -',
            $join,
        );
    }
}
