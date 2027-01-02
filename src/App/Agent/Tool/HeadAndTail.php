<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/**
 * A tool whose long output is shown by its beginning and its end: what a command did is at both, and the whole of it is in the
 * file of the result.
 *
 * spec: brief/agent-loop.md#файлы-результатов
 */
interface HeadAndTail {}
