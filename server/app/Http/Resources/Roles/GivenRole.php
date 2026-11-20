<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\ShownWith;
use App\Support\Permissions\GivenRoleView;
use App\Support\Permissions\HoldingLimit;
use App\Support\PublicId;

/**
 * One person's holding of a role, as the API gives it (docs/design.md PRM-4, PRM-6, PRM-8). Every field
 * is of the visibility class `roles`: the holder sees their own, and a holder of `system.role.view`
 * sees everyone's. Who gave it is a person beside the holding's subject, so it is named only to a caller
 * who may see that person's name, and is null for any other (R129). Where an integration key gave it, the
 * key is named to a caller who may see integration keys, so a key's holding never reads as the command
 * line's. A holding limited to a type of record
 * the catalogue no longer holds gives nothing, and answers no limit.
 */
final readonly class GivenRole implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The holding's id.
     * @param  PersonSummary  $person  Who holds it, as their record says at each read.
     * @param  RoleSummary  $role  The role, as its record says at each read.
     * @param  ?PublicId  $givenByPersonId  Who gave it. Null where the command line tool gave it (OPS-31), where
     *                                      an integration key gave it, and where the caller may not see the
     *                                      name of the person who gave it.
     * @param  ?PublicId  $givenByIntegrationKeyId  The integration key that gave it, where a key did; null where a person or the command line did. Given only to a caller who may see integration keys.
     * @param  \DateTimeInterface  $givenAt  When it was given.
     * @param  ?\DateTimeInterface  $endsAt  When the role ends by itself, where it was given for a time.
     * @param  ?\DateTimeInterface  $lastUsedAt  When the person last did something this role allowed (PRM-8).
     * @param  ?GivenRoleLimit  $limit  The one record the holding is limited to; null for a holding with no limit.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public PersonSummary $person,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public RoleSummary $role,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public ?PublicId $givenByPersonId,
        #[Visibility(VisibilityClass::Roles)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $givenByIntegrationKeyId,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public \DateTimeInterface $givenAt,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public ?\DateTimeInterface $endsAt,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $lastUsedAt,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public ?GivenRoleLimit $limit,
    ) {}

    /**
     * The answer for a holding, with when its role last allowed the holder something; null when never.
     *
     * @param  GivenRoleView  $view  The holding with its role, its holder and who gave it.
     * @param  \Closure(Person): bool  $nameable  Whether the caller may see a person's name, which decides
     *                                            whether the person who gave it is named.
     */
    public static function of(GivenRoleView $view, \Closure $nameable): self
    {
        $givenBy = $view->givenBy;
        $limit = $view->grant->limit();

        return new self(
            $view->grant->publicId(),
            PersonSummary::of($view->person),
            RoleSummary::of($view->role),
            $givenBy !== null && $nameable($givenBy) ? $givenBy->publicId() : null,
            $view->givenByIntegrationKeyId,
            $view->grant->created_at,
            $view->grant->ends_at,
            $view->lastUsedAt,
            $limit instanceof HoldingLimit ? GivenRoleLimit::of($limit) : null,
        );
    }

    /**
     * The person who holds it.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
