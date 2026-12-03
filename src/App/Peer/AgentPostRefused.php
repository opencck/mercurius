<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use RuntimeException;

/**
 * A message or a question of an agent of the network that does not go into the place; the message says why, for the
 * agent that sent it.
 *
 * spec: brief/network.md#сообщения-агента-в-места
 */
final class AgentPostRefused extends RuntimeException {}
