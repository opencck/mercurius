<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Llm\Quota;

/** Reading the small JSON answers of the quota APIs: a wrong shape is an error of the provider, not of the agent. */
final class Json {
    /** @return array<array-key, mixed> the object under "data", or the whole object */
    public static function data(string $body): array {
        /** @var mixed $decoded */
        $decoded = json_decode($body, true, 16);
        if (!is_array($decoded)) {
            throw new \RuntimeException('not a JSON object');
        }
        /** @var mixed $data */
        $data = $decoded['data'] ?? null;
        return is_array($data) ? $data : $decoded;
    }

    /**
     * @param array<array-key, mixed> $object
     * @return array<array-key, mixed> the object under the key; [] when there is none
     */
    public static function object(array $object, string $key): array {
        /** @var mixed $value */
        $value = $object[$key] ?? null;
        return is_array($value) ? $value : [];
    }

    /** @param array<array-key, mixed> $object */
    public static function text(array $object, string $key): string {
        /** @var mixed $value */
        $value = $object[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /** @param array<array-key, mixed> $object a number, or a number in a string; 0 when there is none */
    public static function number(array $object, string $key): float {
        /** @var mixed $value */
        $value = $object[$key] ?? null;
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (float) $value : 0.0;
    }
}
