<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

/** Reads into a decoded JSON answer by its keys; what is not there is null. */
final class Json {
    public static function at(mixed $data, string|int ...$path): mixed {
        foreach ($path as $key) {
            if (!is_array($data) || !array_key_exists($key, $data)) {
                return null;
            }
            /** @var mixed $data */
            $data = $data[$key];
        }
        return $data;
    }

    /** A text at the path; '' when it is not a text. */
    public static function text(mixed $data, string|int ...$path): string {
        /** @var mixed $value */
        $value = self::at($data, ...$path);
        return is_string($value) ? $value : '';
    }

    /** @return array<array-key, mixed> */
    public static function list(mixed $data, string|int ...$path): array {
        /** @var mixed $value */
        $value = self::at($data, ...$path);
        return is_array($value) ? $value : [];
    }
}
