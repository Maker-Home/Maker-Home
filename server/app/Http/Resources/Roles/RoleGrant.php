<?php

declare(strict_types=1);

namespace App\Http\Resources\Roles;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Enums\Permissions\RoleGrantState;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Permissions\GrantLimit;
use App\Support\Permissions\GrantNeeds;
use App\Support\Permissions\RoleGrantView;
use App\Support\PublicId;

/**
 * One person's holding of a role, as the API gives it (PRM-4, PRM-6, PRM-8). Every field
 * is of the visibility class `roles`: the holder sees their own, and a holder of `system.role.view`
 * sees everyone's. Who gave it is a person beside the holding's subject, given as every mention of a
 * person is (SEC-10): to a person signed in and an integration key, and null for a caller not signed in. Where an integration key gave it, the
 * key is named to a caller who may see integration keys, so a key's holding never reads as the command
 * line's. What it lacks of the certifications its role needs, and when one due for renewal stops, are
 * worked out at each read (PRM-7). A holding limited to a type of record the catalogue does not hold gives
 * nothing, and answers no limit.
 */
#[Example(['id' => 'Bs5kD8tL', 'grantedByPersonId' => 'Vc9hM4pQ', 'grantedAt' => '2030-01-15T14:05:00Z', 'endsAt' => null, 'lastUsedAt' => '2030-05-04T18:30:00Z', 'state' => 'counting', 'stopsOn' => null])]
final readonly class RoleGrant implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The holding's id.
     * @param  Reference  $person  Who holds it, as their record says at each read.
     * @param  Reference  $role  The role, as its record says at each read.
     * @param  ?PublicId  $grantedByPersonId  Who gave it. Null where the command line tool gave it (OPS-31), where
     *                                        an integration key gave it, and where the caller is not given a
     *                                        mention of the person who gave it.
     * @param  ?Reference  $grantedByIntegrationKey  The integration key that gave it, where a key did; null where a person or the command line did.
     * @param  \DateTimeInterface  $grantedAt  When it was given.
     * @param  ?\DateTimeInterface  $endsAt  When the role ends by itself, where it is given for a time.
     * @param  ?\DateTimeInterface  $lastUsedAt  When the person last did something this role allowed (PRM-8).
     * @param  ?RoleGrantLimit  $limit  The one record the holding is limited to; null for a holding with no limit.
     * @param  RoleGrantState  $state  Whether it counts now: `stopped` where a certification its role needs does not count for its holder, so it gives nothing until renewed, and `counting` otherwise, a role that carries the global admin permission always (PRM-7).
     * @param  list<UnmetNeed>  $unmetNeeds  The certifications its role needs that do not count for the holder now, each with the day it stopped, so the holding gives nothing until they are renewed (PRM-7); empty where none. A role that carries the global admin permission keeps working, and answers its unmet needs as any other.
     * @param  ?string  $stopsOn  The earliest day on which a certification its role needs, due for renewal now, stops counting (CERT-8); null where none is due.
     * @param  ?Reference  $grantedBy  Who gave it, by name, under the same rule as `grantedByPersonId`: null where the command line tool or an integration key gave it, and where the caller is not given a mention of the person who gave it.
     * @param  list<NeededCertification>  $stopsOnCertifications  The certifications its role needs that count for the holder and stop counting on `stopsOn`, in the order the certifications were made; two due on the same day are both there. Empty where `stopsOn` is null.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] #[References('person')] public Reference $person,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] #[References('role')] public Reference $role,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public ?PublicId $grantedByPersonId,
        #[Visibility(VisibilityClass::Roles)] #[References('integrationKey')] public ?Reference $grantedByIntegrationKey,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public \DateTimeInterface $grantedAt,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public ?\DateTimeInterface $endsAt,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $lastUsedAt,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] public ?RoleGrantLimit $limit,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public RoleGrantState $state,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public array $unmetNeeds,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] #[Format(StringFormat::Date)] public ?string $stopsOn,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] #[References('person')] public ?Reference $grantedBy,
        #[Visibility(VisibilityClass::Roles)] #[AlwaysPresent] #[Derived] public array $stopsOnCertifications,
    ) {}

    /**
     * The answer for a holding, with when its role last allowed the holder something; null when never.
     *
     * @param  RoleGrantView  $view  The holding with its role, its holder and who gave it.
     * @param  \Closure(Person): bool  $mentionGiven  Whether the caller is given a mention of a person, which
     *                                                decides whether the person who gave it is named.
     */
    public static function of(RoleGrantView $view, \Closure $mentionGiven): self
    {
        $grantedBy = $view->grantedBy !== null && $mentionGiven($view->grantedBy) ? $view->grantedBy : null;
        $limit = $view->grant->limit();
        $needs = $view->needs ?? GrantNeeds::none();

        return new self(
            $view->grant->publicId(),
            Reference::of($view->person),
            Reference::of($view->role),
            $grantedBy?->publicId(),
            $view->grantedByIntegrationKey,
            $view->grant->created_at,
            $view->grant->ends_at,
            $view->lastUsedAt,
            $limit instanceof GrantLimit ? RoleGrantLimit::of($limit) : null,
            $needs->status,
            array_map(UnmetNeed::of(...), $needs->unmet),
            $needs->stopsOn,
            $grantedBy === null ? null : Reference::of($grantedBy),
            array_map(NeededCertification::of(...), $needs->stopsOnCertifications),
        );
    }

    /**
     * The person who holds it.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->person->id;
    }
}
