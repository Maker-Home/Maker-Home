<?php

declare(strict_types=1);

namespace App\Http\Resources\NoShows;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\NoShows\RegistrationBlockStatus;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A block from registering for missed classes, as the API gives it (docs/design.md EVT-21): the person,
 * where it stands, the no-show that called for it and that no-show's step now, how many days it runs and
 * from when until when, and who decided it, when, and who ended it early and why. While it waits, its days
 * and its end are what an approval would write now. It is its person's record, given only to a caller who
 * may see that person's name (SEC-10).
 */
final readonly class RegistrationBlock implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The block's id.
     * @param  PersonSummary  $person  Who it blocks.
     * @param  RegistrationBlockStatus  $status  Waiting, declined, withdrawn, active (approved and holding now) or ended (approved and over).
     * @param  RegistrationBlockRegistration  $registration  The no-show that called for it.
     * @param  ?int  $noShowCount  That no-show's step on the person's ladder now; null where it no longer counts.
     * @param  ?int  $days  How many days it runs: while it waits, what an approval would write now; once approved, what was written; null where declined or withdrawn, and while it waits where its no-show no longer calls for a block.
     * @param  ?\DateTimeInterface  $startsAt  When it starts: while it waits, now; once approved, when it was approved; null where declined or withdrawn.
     * @param  ?\DateTimeInterface  $endsAt  When it ends, the start of a day where the organization is, the moment itself counting as over: while it waits, what an approval would write now; once approved, what was written, or when an admin ended it early; null where declined or withdrawn.
     * @param  ?PersonSummary  $decidedBy  Who approved or declined it; null while it waits and where the system withdrew it. Left out for a caller who may not see that admin's name, as who registered a registration is.
     * @param  ?PublicId  $decidedByIntegrationKeyId  The integration key that approved or declined it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?\DateTimeInterface  $decidedAt  When it was decided or withdrawn; null while it waits.
     * @param  ?string  $declineReason  Why it was declined, in the admin's words; null for any other.
     * @param  ?PersonSummary  $endedBy  Who ended it early; null for one not ended early. Left out for a caller who may not see that admin's name.
     * @param  ?PublicId  $endedByIntegrationKeyId  The integration key that ended it early, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?string  $endReason  Why it was ended early, in the admin's words; null for one not ended early.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PersonSummary $person,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public RegistrationBlockStatus $status,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public RegistrationBlockRegistration $registration,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public ?int $noShowCount,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public ?int $days,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $startsAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $endsAt,
        #[Visibility(VisibilityClass::Name)] public ?PersonSummary $decidedBy,
        #[Visibility(VisibilityClass::Name)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $decidedByIntegrationKeyId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $decidedAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?string $declineReason,
        #[Visibility(VisibilityClass::Name)] public ?PersonSummary $endedBy,
        #[Visibility(VisibilityClass::Name)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $endedByIntegrationKeyId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?string $endReason,
    ) {}

    /**
     * The person blocked.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
