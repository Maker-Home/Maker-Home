<?php

declare(strict_types=1);

namespace App\Http\Resources\Memberships;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Memberships\GraceExtensionView;
use App\Support\PublicId;

/**
 * An admin's extension of a membership's grace in force, as the API gives it (PAY-26,
 * SEC-10): until which day grace runs, why, when and by whom. It is what an admin recorded about the
 * member for their own work, so it is part of the member's record and only those who see the admin class
 * of the member see it; the member is never given it.
 */
#[Example(['until' => '2030-06-30', 'reason' => 'Card replaced; paying at the next open night.', 'extendedAt' => '2030-05-04T18:30:00Z'])]
final readonly class MembershipGraceExtension implements PersonRecordResource
{
    /**
     * @param  string  $until  The last day of grace, in the organization's time zone: the membership stands in grace through it, or through the plan's own grace where that runs later.
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  \DateTimeInterface  $extendedAt  When it was extended.
     * @param  ?Reference  $extendedBy  The admin who extended it; null where an integration key did, and left out where the caller may not see the admin's name.
     * @param  ?Reference  $extendedByIntegrationKey  The integration key that extended it, where a key did; null where a person did.
     * @param  PublicId  $memberId  The person whose membership it is; not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] #[Format(StringFormat::Date)] public string $until,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public string $reason,
        #[Visibility(VisibilityClass::Admin)] #[AlwaysPresent] public \DateTimeInterface $extendedAt,
        #[Visibility(VisibilityClass::Admin)] #[References('person')] public ?Reference $extendedBy,
        #[Visibility(VisibilityClass::Admin)] #[References('integrationKey')] public ?Reference $extendedByIntegrationKey,
        private PublicId $memberId,
    ) {}

    /**
     * The answer for an extension in force.
     *
     * @param  GraceExtensionView  $view  The extension, with who made it.
     * @param  PublicId  $memberId  The person whose membership it is.
     *
     * @throws \LogicException For a clearing, which is never in force.
     */
    public static function of(GraceExtensionView $view, PublicId $memberId): self
    {
        $extension = $view->extension;
        if ($extension->until === null || $extension->reason === null) {
            throw new \LogicException('A clearing is never an extension in force.');
        }

        return new self($extension->until, $extension->reason, $extension->created_at, $view->extendedBy === null ? null : Reference::of($view->extendedBy), $view->extendedByIntegrationKey, $memberId);
    }

    /**
     * The member whose record it is.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->memberId;
    }
}
