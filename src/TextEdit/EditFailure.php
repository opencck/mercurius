<?php

declare(strict_types=1);

namespace OpenCCK\TextEdit;

/** An edit that could not be made: nothing of its call was. */
final class EditFailure extends \RuntimeException {
    /**
     * @param int $index the number of the edit in its call, from one
     * @param string $around lines of the text that help to write the edit anew: the places found, or the closest lines
     */
    public function __construct(
        public readonly int $index,
        public readonly Miss $why,
        public readonly int $count = 0,
        public readonly string $around = '',
    ) {
        parent::__construct('edit ' . $index . ': ' . $why->value);
    }
}
