<?php

declare(strict_types=1);

namespace App\Http\Requests\IntegrationKeys;

use App\Http\Requests\ApiRequest;
use App\Support\IntegrationKeys\AllowedNetworks;
use Illuminate\Validation\Validator;

/**
 * A key's allowed networks, as they are sent (docs/design.md API-22, SEC-60): one object of two fields, the
 * building's network by reference and ranges of the key's own, sent whole, in one shape on making a key
 * and on setting its networks. Its words, said once here, are the words of both operations.
 */
final class AllowedNetworksFields
{
    /** The field of making a key that holds the object. */
    public const string FIELD = 'allowedNetworks';

    /** What the object is, where a key is made with it. */
    public const string WORDS = 'Where the key may be used from: the building network, ranges of its own, or both. A call from anywhere else is refused with addressNotAllowed. Left out or null, the key is used from anywhere. It limits nothing the key may do.';

    /** What naming the building's network means. */
    public const string BUILDING_WORDS = 'Whether the key may be used from the building network, the setting buildingNetworkRanges, as it stands at each call: only on a connection straight from the building, never through the tunnel. While that setting is empty, it holds no call.';

    /** What the ranges are. */
    public const string RANGES_WORDS = 'IP addresses or ranges of the key\'s own, IPv4 or IPv6, such as 203.0.113.7 or 2001:db8::/32, each once, at most 32. A range of every address (/0) is refused. Through the tunnel, the address held is the one the front states. Sent empty, buildingNetwork must be true: to let the key be used from anywhere, clear its allowed networks.';

    /**
     * The rules of the object, at a field or as the whole body.
     *
     * @param  string  $prefix  The field's key and a dot, or empty for the whole body.
     * @return array<string, list<mixed>>
     */
    public static function rules(string $prefix): array
    {
        $whole = $prefix === '';
        $field = rtrim($prefix, '.');

        return [
            ...($whole ? [] : [$field => ['sometimes', 'nullable', 'array', 'min:1']]),
            $prefix.AllowedNetworks::BUILDING_NETWORK => [$whole ? 'required' : 'required_with:'.$field, 'boolean:strict'],
            $prefix.AllowedNetworks::RANGES => [$whole ? 'present' : 'present_with:'.$field, 'list', 'max:'.AllowedNetworks::MOST_RANGES],
            $prefix.AllowedNetworks::RANGES.'.*' => ['string'],
        ];
    }

    /**
     * The checks the rules cannot state: each range is an address or a range, not of every address and
     * not listed twice, named by its index; and a setting names the building's network or a range.
     *
     * @param  ApiRequest  $request  The request, its input as sent.
     * @param  string  $prefix  The field's key and a dot, or empty for the whole body.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public static function after(ApiRequest $request, string $prefix): array
    {
        $building = $request->input($prefix.AllowedNetworks::BUILDING_NETWORK);
        $ranges = $request->input($prefix.AllowedNetworks::RANGES);

        return [
            $prefix.AllowedNetworks::RANGES => static function (Validator $validator) use ($prefix, $ranges, $building): void {
                if (! is_array($ranges) || ! array_is_list($ranges)) {
                    return;
                }
                $problem = AllowedNetworks::problemOf($ranges);
                if ($problem !== null) {
                    $validator->errors()->add($prefix.AllowedNetworks::RANGES.'.'.$problem[0], $problem[1]);
                } elseif ($ranges === [] && $building === false) {
                    $validator->errors()->add($prefix.AllowedNetworks::RANGES, 'Name the building network or a range. To let the key be used from anywhere, clear its allowed networks.');
                }
            },
        ];
    }

    /**
     * The setting as validated; null where none was sent, or null was.
     *
     * @param  ApiRequest  $request  The request, validated.
     * @param  string  $prefix  The field's key and a dot, or empty for the whole body.
     */
    public static function of(ApiRequest $request, string $prefix): ?AllowedNetworks
    {
        $building = $request->validated($prefix.AllowedNetworks::BUILDING_NETWORK);
        $ranges = $request->validated($prefix.AllowedNetworks::RANGES);
        if (! is_bool($building) || ! is_array($ranges)) {
            return null;
        }

        return AllowedNetworks::fromSent($building, array_values(array_filter($ranges, static fn (mixed $range): bool => is_string($range))));
    }
}
