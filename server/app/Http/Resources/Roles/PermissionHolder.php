<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Permissions\PermissionHolding;
use App\Support\PublicId;

/**
 * One person who holds a permission, with the roles that give it to them (docs/design.md PRM-8).
 */
final readonly class PermissionHolder implements PersonRecordAnswer
{
    /**
     * @param  PersonSummary  $person  The person.
     * @param  list<RoleSummary>  $roles  The roles that give the person the permission.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public PersonSummary $person,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public array $roles,
    ) {}

    /**
     * The answer for one holder.
     *
     * @param  PermissionHolding  $holding  The person and the roles.
     */
    public static function of(PermissionHolding $holding): self
    {
        return new self(PersonSummary::of($holding->person), array_map(RoleSummary::of(...), $holding->roles));
    }

    /**
     * The person.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
