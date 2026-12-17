<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/**
 * An irreversible tool no saved grant covers: its card is asked for every call and offers only "once" and "refuse" —
 * neither this conversation, nor for good, nor the grant of a job or a project, nor a subagent's way round the card.
 *
 * spec: brief/internet.md#известные-голоса — a person's voiceprint is remembered by the member's card each time
 */
interface AskedEveryTime {}
