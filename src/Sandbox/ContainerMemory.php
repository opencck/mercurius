<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

/**
 * The memory of the container of the executor: every command of every context shares it. Without the cache of files the
 * kernel gives back by itself: with it a container that only read a lot would look full.
 *
 * spec: brief/agent-loop.md#ресурсы-сервера-и-песочницы
 */
final class ContainerMemory {
    public function __construct(private readonly string $cgroup = '/sys/fs/cgroup') {}

    /** @return array{used: int, limit: ?int}|null limit: null — none is set; null — not known here */
    public function read(): ?array {
        $used = $this->number('memory.current');
        if ($used === null) {
            return null;
        }
        $stat = $this->file('memory.stat');
        $cache = $stat !== null && preg_match('~^inactive_file (\d+)$~m', $stat, $m) === 1 ? (int) $m[1] : 0;
        return ['used' => max(0, $used - $cache), 'limit' => $this->number('memory.max')];
    }

    private function number(string $name): ?int {
        $text = trim($this->file($name) ?? '');
        return preg_match('~^\d{1,18}$~D', $text) === 1 ? (int) $text : null;
    }

    private function file(string $name): ?string {
        $path = $this->cgroup . '/' . $name;
        $text = is_readable($path) ? @file_get_contents($path) : false;
        return $text === false ? null : $text;
    }
}
