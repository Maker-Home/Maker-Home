<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Http\Resources\Reference;

/**
 * The type of record a field that holds a {@see Reference}, or a list of them, mentions, by the name the
 * contract writes in the field's `x-references`: `#[References('person')]`.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class References
{
    /** The type of record a person reference mentions. */
    public const string PERSON = 'person';

    /**
     * The type of record an integration key reference mentions: named to a person signed in and to a key, and left
     * out for any other caller (SEC-10), so the field is never always there.
     */
    public const string INTEGRATION_KEY = 'integrationKey';

    /**
     * The type of record a reference of a plugin's table mentions where it is not a person: the one the
     * field `recordType` beside it names (INT-6), so one field mentions any of several types.
     */
    public const string RECORD_TYPE = 'recordType';

    /**
     * @param  string  $type  The type of record mentioned, as the contract names it: `person`, `area`, `program`.
     */
    public function __construct(public string $type) {}
}
