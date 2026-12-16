<?php

declare(strict_types=1);

namespace App\Http\Requests\Places;

use App\Support\Api\InputIdNames;
use App\Support\People\PostalAddress;

/**
 * The rules the form requests of tools and areas share (docs/design.md ACC-29, ACC-12, D285): how a
 * name, an id, an area's address and the reason of an out-of-service mark are sent.
 */
final class PlaceFields
{
    /** The longest name of a tool or an area, in characters. */
    public const int NAME_LENGTH = 100;

    /** The rules of a name: text of one character up to the longest. */
    public const array NAME_RULES = ['string', 'min:1', 'max:'.self::NAME_LENGTH];

    /** The shape of a record's id. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** The longest reason of an out-of-service mark, in characters. */
    public const int REASON_LENGTH = 200;

    /**
     * The rules of an area's address, as a person's postal address is sent: null clears it.
     *
     * @return array<string, list<string>>
     */
    public static function addressRules(): array
    {
        return [
            'address' => ['sometimes', 'nullable', 'array', 'min:1'],
            'address.lines' => ['required_with:address', 'list', 'min:1', 'max:3'],
            'address.lines.*' => ['string', 'max:200'],
            'address.city' => ['required_with:address', 'string', 'max:100'],
            'address.region' => ['required_with:address', 'string', 'max:100'],
            'address.postalCode' => ['required_with:address', 'string', 'max:20'],
            'address.country' => ['required_with:address', 'string', 'regex:/^[A-Z]{2}$/'],
        ];
    }

    /**
     * The address an area's body sent, as its rules passed it; null for null, or for none sent.
     *
     * @param  ?array<mixed>  $sent  The validated value of `address`: the five fields; null for null.
     */
    public static function addressOf(?array $sent): ?PostalAddress
    {
        if ($sent === null) {
            return null;
        }
        $lines = array_values(array_map(static fn (mixed $line): string => is_string($line) ? $line : '', is_array($sent['lines'] ?? null) ? $sent['lines'] : []));
        $text = static fn (string $field): string => is_string($sent[$field] ?? null) ? $sent[$field] : '';

        return new PostalAddress($lines, $text('city'), $text('region'), $text('postalCode'), $text('country'));
    }
}
