<?php

declare(strict_types=1);

namespace App\Http\Resources\Imports;

use App\Support\Contract\Example;

/**
 * One field in which a record here differs from what the source gives, on a line of an import run (MIG-3).
 */
#[Example(['field' => 'startsAt', 'source' => '2030-05-04T18:00:00Z', 'here' => '2030-05-04T19:00:00Z'])]
final readonly class ImportRecordDifference
{
    /**
     * @param  string  $field  The field that differs, by the name the record's own answer gives it: `startsAt`,
     *                         `place`, `dueOn`, `price`.
     * @param  ?string  $source  The value at the source, in words; a moment as ISO 8601 in UTC, an amount as its
     *                           words, a status as the API names it, an access card's value as the source gives
     *                           it. Null where the source gives none, and where the line withholds the value, as
     *                           for the legal name an ID check accepted.
     * @param  ?string  $here  The value here, in words, as `source` is; null where nothing is held here, and where
     *                         the line withholds the value.
     */
    public function __construct(
        public string $field,
        public ?string $source,
        public ?string $here,
    ) {}
}
