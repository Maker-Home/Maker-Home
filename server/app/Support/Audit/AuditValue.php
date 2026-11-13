<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * A column's value as the trail keeps it: a JSON scalar, or null.
 *
 * Values come from a model's stored attributes, which are mostly strings already. A moment becomes ISO
 * 8601 in UTC, a float becomes its text (so the fingerprint never meets a float's rounding), a backed
 * enum its value, and bytes that are not UTF-8 become `base64:` and their base64.
 */
final class AuditValue
{
    /**
     * The value as the trail keeps it.
     *
     * @param  array<mixed>|scalar|object|null  $value  A stored attribute.
     *
     * @throws \InvalidArgumentException For a value with no stored form: an array, or an object that is
     *                                   not a moment, an enum or a string.
     */
    public static function of(mixed $value): string|int|bool|null
    {
        return match (true) {
            $value === null, is_int($value), is_bool($value) => $value,
            is_float($value) => (string) $value,
            is_string($value) => mb_check_encoding($value, 'UTF-8') ? $value : 'base64:'.base64_encode($value),
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \Stringable => self::of((string) $value),
            default => throw new \InvalidArgumentException('A '.get_debug_type($value).' has no stored form for the audit trail.'),
        };
    }
}
