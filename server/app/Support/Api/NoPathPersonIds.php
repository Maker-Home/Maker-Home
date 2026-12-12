<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\Permissions\PathPersonIds;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\PublicId;

/**
 * Whose a path's record is, until the permissions part binds its own answer: a person is their own
 * record, any other record is nobody's, nothing is seen with powers that are not live, and nobody teaches.
 */
final readonly class NoPathPersonIds implements PathPersonIds
{
    /**
     * A person, or nobody.
     *
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function getPersonId(object $record): ?PublicId
    {
        return $record instanceof Person ? $record->publicId() : null;
    }

    /**
     * Nobody.
     *
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function getPayerId(object $record): ?PublicId
    {
        return null;
    }

    /**
     * Nothing.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PublicId  $personId  The person the fields belong to.
     * @return list<VisibilityClass>
     */
    #[\Override]
    public function visibleClassesWithPowersLive(Caller $caller, PublicId $personId): array
    {
        return [];
    }

    /**
     * Nobody teaches.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $permission  What the operation requires.
     * @param  object  $record  The record a path id was resolved to.
     */
    #[\Override]
    public function isInstructorOf(Caller $caller, Permission $permission, object $record): bool
    {
        return false;
    }
}
