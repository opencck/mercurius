<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

/** Which tab of which profile of which context a member means, as they said it: checked by AppBrowserTabs::place(). */
final class TabAddress {
    public function __construct(public readonly string $context, public readonly string $profile, public readonly string $id) {}
}
