<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/**
 * An irreversible tool whose card offers only this once, for good — of this exact action of this member — or refuse:
 * no grant of the conversation, no wider grant of the tool, no grant of a job or a project covers it. Its key is
 * strict, and after outside data a grant is used only if it was given after outside data, as any grant.
 *
 * spec: brief/internet.md#известные-голоса — a voice is remembered by the member's card, or by their grant for good
 */
interface ExactGrantOnly {}
