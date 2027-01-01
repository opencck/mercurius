<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/**
 * A tool that works on a connected machine: it is off while no machine is connected, and the reason is the machine, not
 * an empty category of models.
 *
 * spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить
 */
interface NeedsMachine extends Available {}
