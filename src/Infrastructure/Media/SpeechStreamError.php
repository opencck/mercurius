<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

/** A stream of speech that gave no text: the model refused, the link broke or the time ran out. */
final class SpeechStreamError extends \RuntimeException {}
