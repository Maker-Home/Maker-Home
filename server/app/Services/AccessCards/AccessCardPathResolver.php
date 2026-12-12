<?php

declare(strict_types=1);

namespace App\Services\AccessCards;

use App\Contracts\PathRecordResolver;
use App\Models\AccessCards\AccessCard;
use App\Models\People\Person;

/**
 * Resolves `accessCardId` in a path (docs/design.md SEC-10, ACC-6): a person's card, unassigned or not, by
 * its public id, under the person the path named before it. A card of another person is none, so it is
 * answered not found. Whether the caller may reach it is the permission function's, asked next.
 */
final readonly class AccessCardPathResolver implements PathRecordResolver
{
    /**
     * @param  AccessCards  $cards  The cards.
     */
    public function __construct(private AccessCards $cards) {}

    /**
     * The card an id names, of the person before it.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The records before it: the person.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?AccessCard
    {
        $person = $resolvedBefore['personId'] ?? null;

        return $person instanceof Person ? $this->cards->ofPerson($person, $value) : null;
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
