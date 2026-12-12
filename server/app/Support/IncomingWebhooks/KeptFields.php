<?php

declare(strict_types=1);

namespace App\Support\IncomingWebhooks;

use App\Contracts\Capabilities\WebhookReceiver;

/**
 * The fields of a JSON call that a receiver keeps (docs/design.md PAY-1, PAY-3, LOG-3), for a receiver's
 * {@see WebhookReceiver::redact()}: the call's JSON object with every field
 * the receiver does not name taken out, written again as JSON, so what is stored is what the receiver's
 * own processing reads and nothing more.
 *
 * A list of what is kept names each field: a name alone (`'id'`) keeps a field whose value is text, a
 * finite number, true or false, or null, and never one holding an object or a list, nor a number too
 * large to be read as one; a name with a list of its own
 * (`'amount' => ['value', 'currency']`) keeps an object and, inside it, what that list names; a name
 * ending in `[]` with a list of its own (`'errors[]' => ['code']`) keeps a list of objects, each by that
 * list. A field named but missing, or holding a value of another type than named, is left out. A body
 * that is not a JSON object keeps an empty object.
 */
final class KeptFields
{
    /** How deep a call's JSON is read. */
    private const int DEPTH = 64;

    /**
     * What is kept of a JSON body, as JSON.
     *
     * @param  string  $body  The body as it arrived.
     * @param  array<int|string, string|array<int|string, mixed>>  $fields  What is kept, as the class header says.
     *
     * @throws \JsonException When what is kept cannot be written as JSON, which a value read from JSON always can.
     */
    public static function ofJson(#[\SensitiveParameter] string $body, array $fields): string
    {
        $decoded = json_decode($body, true, self::DEPTH);

        return self::encode(is_array($decoded) && ! array_is_list($decoded) ? self::pick($decoded, $fields) : []);
    }

    /**
     * What a list names of an object.
     *
     * @param  array<array-key, mixed>  $from  The object.
     * @param  array<int|string, string|array<int|string, mixed>>  $fields  What is kept of it.
     * @return array<string, mixed>
     */
    public static function pick(array $from, array $fields): array
    {
        $kept = [];
        foreach ($fields as $key => $field) {
            if (is_int($key)) {
                if (is_string($field) && array_key_exists($field, $from) && self::isBare($from[$field])) {
                    $kept[$field] = $from[$field];
                }

                continue;
            }
            if (! is_array($field)) {
                continue;
            }
            /** @var array<int|string, string|array<int|string, mixed>> $field */
            if (str_ends_with($key, '[]')) {
                $name = substr($key, 0, -2);
                $items = $from[$name] ?? null;
                if (is_array($items) && array_is_list($items)) {
                    $kept[$name] = array_values(array_map(static fn (array $item): array => self::pick($item, $field), array_filter($items, is_array(...))));
                }

                continue;
            }
            $inner = $from[$key] ?? null;
            if (is_array($inner) && ($inner === [] || ! array_is_list($inner))) {
                $kept[$key] = self::pick($inner, $field);
            }
        }

        return $kept;
    }

    /**
     * Whether a value is one a name alone keeps: text, a finite number, true or false, or null. A number
     * JSON writes too large for a float is read as infinite, and no JSON can write it again.
     *
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  A value read from the call's JSON.
     */
    private static function isBare(mixed $value): bool
    {
        return $value === null || is_string($value) || is_int($value) || is_bool($value) || (is_float($value) && is_finite($value));
    }

    /**
     * Write what is kept as JSON: an object stays an object even when nothing of it is kept.
     *
     * @param  array<string, mixed>  $kept  What is kept.
     *
     * @throws \JsonException When it cannot be written.
     */
    public static function encode(array $kept): string
    {
        return json_encode(self::objects($kept), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Every object of what is kept as an object, so an empty one is written `{}`; a list stays a list.
     *
     * @param  array<array-key, mixed>  $value  A value of what is kept.
     * @return object|list<mixed>
     */
    private static function objects(array $value): object|array
    {
        $out = array_map(static fn (mixed $item): mixed => is_array($item) ? self::objects($item) : $item, $value);

        return array_is_list($out) && $out !== [] ? $out : (object) $out;
    }
}
