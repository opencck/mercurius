<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\App\Api\WsApiKeys;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Repository\MemberRepository;

use function Mercurius\I18n\t;

/**
 * The owner's `/apikey`: keys of the WebSocket API. `new <member> [name]` shows a key once, `list` names the keys
 * that work, `revoke <#>` takes one away.
 *
 * spec: brief/operations.md#второй-мессенджер-websocket-api
 */
final class ApiKeyCommands {
    public function __construct(
        private readonly WsApiKeys $keys,
        private readonly MemberRepository $members,
    ) {}

    public function handle(string $argument): string {
        $parts = preg_split('~\s+~', trim($argument), 3) ?: [];
        $action = $parts[0] ?? '';
        if ($action === 'list' || $action === '') {
            return $this->keys->text();
        }
        if ($action === 'new') {
            $target = $this->members->find((int) ltrim($parts[1] ?? '0', '#'));
            if ($target === null || $target->status !== MemberStatus::Active) {
                return t('api.keys.usage');
            }
            $key = $this->keys->issue($target, $parts[2] ?? '');
            return sprintf(t('api.keys.issued'), $target->displayName ?? ('#' . $target->id), $key);
        }
        if ($action === 'revoke') {
            return $this->keys->revoke((int) ltrim($parts[1] ?? '0', '#')) ? t('api.keys.revoked') : t('api.keys.no_key');
        }
        return t('api.keys.usage');
    }
}
