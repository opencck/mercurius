<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

/**
 * A tool that may change files of the machine its call names (`machine_id`, fixed before the call): the trees of the
 * folders of that machine are read again after it.
 *
 * spec: brief/client-app.md#протокол-обозревателя
 */
interface ChangesMachine {}
