<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use App\Contracts\PathRecordResolver;
use App\Models\InstructorPay\PersonEarning;

/**
 * Resolves `personEarningId` in a path to its line of earnings (docs/design.md SEC-10): whether the
 * caller may reach it, as its instructor or by a role, is the permission function's, asked next, and one
 * the caller may not reach is answered as one that names nothing.
 */
final readonly class PersonEarningPathResolver implements PathRecordResolver
{
    /**
     * @param  PersonEarningReader  $reader  The lines.
     */
    public function __construct(private PersonEarningReader $reader) {}

    /**
     * The line an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it, which do not narrow one.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?PersonEarning
    {
        return $this->reader->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
