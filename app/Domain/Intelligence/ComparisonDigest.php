<?php

namespace App\Domain\Intelligence;

/** Canonical JSON for immutable, content-addressed research metadata and bounded rows. */
final class ComparisonDigest
{
    public static function encode(array $value): string
    {
        return json_encode(self::canonical($value), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES);
    }

    public static function hash(array $value): string
    {
        return hash('sha256', self::encode($value));
    }

    private static function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = self::canonical($item);
            }
        }
        unset($item);

        return $value;
    }
}
