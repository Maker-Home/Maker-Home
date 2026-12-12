<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\References;
use App\Support\Permissions\PermissionHolderGrants;
use App\Support\PublicId;

/**
 * One person who holds a permission, with the roles and the certifications that give it to them
 * (docs/design.md PRM-3, PRM-5, PRM-8). A person whom only a certification gives it has no roles.
 */
final readonly class PermissionHolder implements PersonRecordResource
{
    /**
     * @param  Reference  $person  The person.
     * @param  list<Reference>  $roles  The roles that give the person the permission.
     * @param  list<PermissionCertification>  $certifications  The certifications of theirs that give it now, beside the roles.
     * @param  list<RoleGrantLimit>  $limitedTo  The records the person holds it on alone, where only limited holdings give it; empty where they hold it everywhere.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[References('role')] public array $roles,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public array $certifications,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public array $limitedTo,
    ) {}

    /**
     * The answer for one holder.
     *
     * @param  PermissionHolderGrants  $holderGrants  The person and the roles.
     * @param  list<PermissionCertification>  $certifications  The answers for the certifications that give it to them.
     */
    public static function of(PermissionHolderGrants $holderGrants, array $certifications): self
    {
        return new self(Reference::of($holderGrants->person), array_map(Reference::of(...), $holderGrants->roles), $certifications, array_map(RoleGrantLimit::of(...), $holderGrants->limitedTo));
    }

    /**
     * The person.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->person->id;
    }
}
