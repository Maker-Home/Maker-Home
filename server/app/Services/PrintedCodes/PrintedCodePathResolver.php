<?php

declare(strict_types=1);

namespace App\Services\PrintedCodes;

use App\Contracts\PathRecordResolver;
use App\Models\People\Person;
use App\Models\PrintedCodes\PrintedCode;

/**
 * Resolves `printedCodeId` in a path (docs/design.md SEC-10, ACC-4): a person's printed code, revoked or
 * not, by its public id, under the person the path named before it. A code of another person is none, so
 * it is answered not found. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class PrintedCodePathResolver implements PathRecordResolver
{
    /**
     * @param  PrintedCodes  $codes  The codes.
     */
    public function __construct(private PrintedCodes $codes) {}

    /**
     * The code an id names, of the person before it.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?PrintedCode
    {
        $person = $resolvedBefore['personId'] ?? null;

        return $person instanceof Person ? $this->codes->ofPerson($person, $value) : null;
    }
}
