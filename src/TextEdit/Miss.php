<?php

declare(strict_types=1);

namespace OpenCCK\TextEdit;

/** Why an edit was not made. */
enum Miss: string {
    case Empty = 'empty';
    case Blank = 'blank';
    case Same = 'same';
    case None = 'none';
    case Several = 'several';
    case NotText = 'not_text';
}
