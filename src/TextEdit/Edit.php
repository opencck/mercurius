<?php

declare(strict_types=1);

namespace OpenCCK\TextEdit;

/** One replacement in a text: $old, found once (or everywhere with $all), becomes $new. */
final class Edit {
    /** edits of one call and the bytes of all of them together */
    public const COUNT_MAX = 20;
    public const BYTES_MAX = 524_288;

    public function __construct(
        public readonly string $old,
        public readonly string $new,
        public readonly bool $all = false,
    ) {}

    /**
     * The edits of a call as the model wrote them.
     *
     * @return list<self>|string the edits, or the key of the words that say what is wrong
     */
    public static function listFrom(mixed $raw): array|string {
        if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
            return 'edit.bad_list';
        }
        if (count($raw) > self::COUNT_MAX) {
            return 'edit.too_many';
        }
        $edits = [];
        $bytes = 0;
        /** @var mixed $item */
        foreach ($raw as $item) {
            if (!is_array($item)) {
                return 'edit.bad_list';
            }
            /** @var mixed $old */
            $old = $item['old'] ?? null;
            /** @var mixed $new */
            $new = $item['new'] ?? null;
            /** @var mixed $all */
            $all = $item['all'] ?? false;
            if (!is_string($old) || !is_string($new) || !is_bool($all)) {
                return 'edit.bad_list';
            }
            $bytes += strlen($old) + strlen($new);
            $edits[] = new self($old, $new, $all);
        }
        return $bytes > self::BYTES_MAX ? 'edit.too_big' : $edits;
    }

    /** @return array{old: string, new: string, all: bool} */
    public function toArray(): array {
        return ['old' => $this->old, 'new' => $this->new, 'all' => $this->all];
    }
}
