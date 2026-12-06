<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

/**
 * Which client a connect command installs: the commit of clients/connect this instance was built with, and — once
 * the owner published a release — its version and the SHA-256 of each binary. The hashes are part of this repository,
 * not fetched from GitHub at run time: a release swapped there does not pass the check.
 *
 * spec: brief/connections.md#автозапуск-обновление-и-подпись
 */
final class ConnectRelease {
    /** @param array<string, string> $sha256 target (linux-amd64) => hex */
    public function __construct(
        public readonly string $commit,
        public readonly ?string $version,
        public readonly array $sha256,
    ) {}

    public static function fromFile(string $path): ?self {
        if (!is_file($path)) {
            return null;
        }
        try {
            /** @var mixed $v */
            $v = json_decode((string) file_get_contents($path), true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($v) || !isset($v['commit']) || !is_string($v['commit']) || preg_match('/^[0-9a-f]{7,40}$/', $v['commit']) !== 1) {
            return null;
        }
        $version = isset($v['version']) && is_string($v['version']) && preg_match('/^v\d+\.\d+\.\d+$/', $v['version']) === 1 ? $v['version'] : null;
        $sums = [];
        /** @var mixed $raw */
        $raw = $v['sha256'] ?? [];
        if (is_array($raw)) {
            /** @var mixed $hex */
            foreach ($raw as $target => $hex) {
                if (is_string($target) && preg_match('/^(linux|darwin|windows)-(amd64|arm64)$/', $target) === 1 && is_string($hex) && preg_match('/^[0-9a-f]{64}$/', $hex) === 1) {
                    $sums[$target] = $hex;
                }
            }
        }
        return new self($v['commit'], $version, $sums);
    }

    /**
     * The release a machine of this system should run, for `update`: its version and the hash of its binary; null —
     * no release published for it.
     *
     * spec: brief/connections.md#автозапуск-обновление-и-подпись
     * @return array{version: string, sha256: string}|null
     */
    public function forTarget(string $os, string $arch): ?array {
        $sum = $this->sha256[$os . '-' . $arch] ?? null;
        return $this->version === null || $sum === null ? null : ['version' => $this->version, 'sha256' => $sum];
    }
}
