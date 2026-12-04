<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/**
 * A tool offered to the owner and to every run that has at least one tool, whatever its list says: it tells the run
 * about the others. A run that only talks gets no tool, this one too.
 *
 * spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить
 */
interface OfferedWithTools {
}
