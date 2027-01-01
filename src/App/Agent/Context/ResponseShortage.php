<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Context;

/** What has no room for even the smallest response limit: the token budget of the run or the window of the model. */
enum ResponseShortage {
    case Budget;
    case Window;
}
