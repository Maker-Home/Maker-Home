<?php

declare(strict_types=1);

namespace App\Services\Badges;

use App\Contracts\PathRecordResolver;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;

/**
 * Resolves `badgeEnrollmentId` in a path (docs/design.md SEC-10, POR-5): a person's enrollment, revoked or
 * not, by its public id, under the person the path named before it. An enrollment of another person is
 * none, so it is answered not found. Whether the caller may reach it is the permission function's, asked
 * next.
 */
final readonly class BadgeEnrollmentPathResolver implements PathRecordResolver
{
    /**
     * @param  BadgeEnrollments  $enrollments  The enrollments.
     */
    public function __construct(private BadgeEnrollments $enrollments) {}

    /**
     * The enrollment an id names, of the person before it.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?BadgeEnrollment
    {
        $person = $resolvedBefore['personId'] ?? null;

        return $person instanceof Person ? $this->enrollments->ofPerson($person, $value) : null;
    }

    /**
     * The record it is a part of: it narrows to the `personId` before it, and answers another's as none.
     */
    #[\Override]
    public function parentParameter(): string
    {
        return 'personId';
    }
}
