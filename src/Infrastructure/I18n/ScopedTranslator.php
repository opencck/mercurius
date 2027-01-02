<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\I18n;

use Closure;
use Mercurius\I18n\CatalogTranslator;
use Mercurius\I18n\Translator;
use Revolt\EventLoop\FiberLocal;

/**
 * The language of the agent, and for the time of one read the language a client names: the sections of management come in
 * the language of the interface. The choice lives in the fiber of that read, so no other request and nothing that is
 * written or sent takes it.
 *
 * spec: brief/client-app.md#чтения-разделов-управления
 * ref: references/hermes-agent/agent/i18n.py@e96221fa:L248-L268 (t) — the language may be named for a call; here for a
 *      whole read, for the texts are asked for deep inside of it
 */
final class ScopedTranslator implements Translator {
    /** @var FiberLocal<Translator|null> */
    private readonly FiberLocal $scope;

    /** @param array<string, array<string, string>> $catalogs the default language first */
    public function __construct(private readonly Translator $agent, private readonly array $catalogs) {
        /** @var FiberLocal<Translator|null> $scope */
        $scope = new FiberLocal(static fn(): ?Translator => null);
        $this->scope = $scope;
    }

    /** A language there is a catalog for, named exactly; anything else — null, the language of the agent. */
    public function allowed(mixed $language): ?string {
        return is_string($language) && in_array($language, $this->agent->languages(), true) ? $language : null;
    }

    /**
     * @template T
     * @param Closure(): T $read
     * @return T
     */
    public function within(?string $language, Closure $read): mixed {
        if ($language === null || $language === $this->agent->language()) {
            return $read();
        }
        $before = $this->scope->get();
        $this->scope->set(new CatalogTranslator($language, $this->catalogs));
        try {
            return $read();
        } finally {
            $this->scope->set($before);
        }
    }

    private function now(): Translator {
        return $this->scope->get() ?? $this->agent;
    }

    public function t(string $key, array $params = []): string {
        return $this->now()->t($key, $params);
    }

    public function plural(string $key, int $count, array $params = []): string {
        return $this->now()->plural($key, $count, $params);
    }

    public function language(): string {
        return $this->now()->language();
    }

    public function languages(): array {
        return $this->agent->languages();
    }
}
