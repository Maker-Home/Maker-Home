<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The one answer to a merge that names, in its body, a record that cannot be found (docs/design.md
 * MEM-14, SEC-10): one never on record, or merged already, answered alike.
 */
final class MergeReference
{
    /**
     * The refusal, with code `unknownReference`, naming the field at fault.
     *
     * @param  string  $field  The field of the body that names the record.
     */
    public static function unknown(string $field): Refusal
    {
        return new Refusal(
            RefusalCode::UnknownReference,
            'One of the records named cannot be merged.',
            "{$field} names no person who can be reached.",
            [$field => 'No such person.'],
        );
    }
}
