<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * One thing a person may do, which of their roles and their certifications give it, and whether they hold
 * it by their standing (PRM-3, PRM-5, PRM-8, PRM-11, DIR-2). A permission only a
 * certification gives has no roles. The person is named by {@see personId()} and not by a
 * field.
 */
#[Example(['permission' => 'access.tool.use', 'grantedInGoodStanding' => false])]
final readonly class PersonPermission implements PersonRecordResource
{
    /**
     * @param  Permission  $permission  The permission.
     * @param  list<Reference>  $roles  The roles of the person's that give it.
     * @param  list<PermissionCertification>  $certifications  The certifications of the person's that give it now, beside the roles.
     * @param  list<RoleGrantLimit>  $limitedTo  The records it is given on alone, where only limited holdings give it; empty where it is given everywhere.
     * @param  bool  $grantedInGoodStanding  Whether the person holds it now by being in good standing or in
     *                                       grace, with or without a role.
     * @param  PublicId  $personId  Whose it is; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public Permission $permission,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] #[References('role')] public array $roles,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public array $certifications,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public array $limitedTo,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public bool $grantedInGoodStanding,
        private PublicId $personId,
    ) {}

    /**
     * The person whose permission it is.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
