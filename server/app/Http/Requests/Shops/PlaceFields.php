<?php

declare(strict_types=1);

namespace App\Http\Requests\Shops;

/**
 * The rules the form requests of shops, tools and areas share (docs/design.md ACC-29, ACC-12): how a
 * name, an id and the reason of an out-of-service mark are sent.
 */
final class PlaceFields
{
    /** The longest name of a shop, a tool or an area, in characters. */
    public const int NAME_LENGTH = 100;

    /** The rules of a name: text of one character up to the longest. */
    public const array NAME_RULES = ['string', 'min:1', 'max:'.self::NAME_LENGTH];

    /** The shape of a record's id. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22}$/';

    /** The longest reason of an out-of-service mark, in characters. */
    public const int REASON_LENGTH = 200;
}
