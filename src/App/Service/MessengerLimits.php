<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Mercurius\Messenger\Capabilities;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\ChatCapabilities;

/**
 * What the channel of a chat can do: its message length and file limits. A channel over several messengers answers
 * for the chat's own one; a single channel answers for itself.
 *
 * spec: brief/channels.md#возможности-мессенджера — the core reads capabilities, it does not guess them by the channel's name
 */
final class MessengerLimits {
    public static function of(Messenger $messenger, string $chatId): Capabilities {
        return $messenger instanceof ChatCapabilities ? $messenger->capabilitiesOf($chatId) : $messenger->capabilities();
    }
}
