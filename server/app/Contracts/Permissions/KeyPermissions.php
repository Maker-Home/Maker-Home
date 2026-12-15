<?php

declare(strict_types=1);

namespace App\Contracts\Permissions;

use App\Enums\Catalogue\Permission;
use App\Support\Permissions\KeyGrant;
use App\Support\PublicId;

/**
 * The permissions an integration key was given from the catalogue (docs/design.md PRM-12, API-22): the
 * key's own facts, which the permission function reads when a key calls alone. It decides nothing: the
 * permission function says what they allow, a key given the global admin permission holding every
 * permission a role can give (PRM-3). A key tied to hardware of a type that is pointed at a session holds
 * what it holds only at the session it reaches now (HW-11).
 */
interface KeyPermissions
{
    /**
     * What a live key was given.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    public function listGranted(PublicId $integrationKeyId): array;

    /**
     * What a live key was given, and where it holds it: for every record, or only at the session its
     * hardware reaches now.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     */
    public function getGrant(PublicId $integrationKeyId): KeyGrant;

    /**
     * What each of some keys holds, and where, as {@see getGrant()} answers for one, read in a fixed number
     * of statements however many there are.
     *
     * @param  list<PublicId>  $integrationKeyIds  The keys' ids.
     * @return array<string, KeyGrant> By the key's id, each asked given one.
     */
    public function getGrants(array $integrationKeyIds): array;
}
