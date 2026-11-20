<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Directory` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Directory
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'changeDirectoryListing',
        'changeProfileField',
        'createProfileField',
        'removePersonPhoto',
        'retireProfileField',
        'setPersonOrientationPhoto',
        'setPersonPhoto',
        'setPersonProfileFields',
    ];
}
