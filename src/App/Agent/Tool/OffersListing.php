<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool;

/**
 * A tool whose card offers, next to "this once", to put what the call names into the list it is missing from. The press is
 * the decision of the owner of the agent: the tool does both in the same call, without a second card.
 *
 * spec: brief/models.md#модель-вне-списка
 */
interface OffersListing {
    /** what the card's button puts on the list */
    public const LISTED = 'list';

    /**
     * @param array<string, mixed> $args
     * @return string|null the list in words; null — an ordinary call, the card has its ordinary buttons
     */
    public function listing(array $args): ?string;
}
