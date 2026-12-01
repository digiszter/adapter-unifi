<?php

declare(strict_types=1);

namespace SchoolOsAdapter\Unifi;

/** A scalar of the controller's JSON as the adapter reads it: anything else counts as empty. */
final class Value
{
    public static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    public static function int(mixed $value): int
    {
        return is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)) ? (int) $value : 0;
    }

    /**
     * The JSON objects of a list (anything else is dropped).
     *
     * @return list<array<string,mixed>>
     */
    public static function objects(mixed $value): array
    {
        $result = [];
        foreach (is_array($value) ? $value : [] as $item) {
            if (is_array($item)) {
                /** @var array<string,mixed> $item */
                $result[] = $item;
            }
        }
        return $result;
    }
}
