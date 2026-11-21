<?php

declare(strict_types=1);

namespace App\Http\Resources\NoShows;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\NoShows\NoShowAppealStatus;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\Registrations\Registration;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An appeal of a no-show, as the API gives it (docs/design.md EVT-22): the person, the no-show and its
 * class, where the appeal stands, the person's words and when they appealed, who declined it, when and
 * why, and the block the no-show called for, which only a caller who reads blocks is given. It is its
 * person's record, given only to a caller who may see that person's name (SEC-10).
 */
final readonly class NoShowAppeal implements PersonRecordAnswer, ShownForRecord
{
    /**
     * @param  PublicId  $id  The appeal's id.
     * @param  PersonSummary  $person  Whose no-show it is.
     * @param  RegistrationBlockRegistration  $registration  The no-show appealed, its class and the day the class ended.
     * @param  NoShowAppealStatus  $status  Waiting, granted (the no-show excused or its block ended early at or after the appeal), declined, or withdrawn (the no-show stopped counting otherwise).
     * @param  string  $reason  Why, in the person's words.
     * @param  \DateTimeInterface  $appealedAt  When it was made.
     * @param  ?PersonSummary  $declinedBy  Who declined it; null for one not declined. Left out for a caller who may not see that admin's name, as who decided a block is.
     * @param  ?PublicId  $declinedByIntegrationKeyId  The integration key that declined it, where a key did; null otherwise. Given only to a caller who may see integration keys.
     * @param  ?\DateTimeInterface  $declinedAt  When it was declined; null for one not declined.
     * @param  ?string  $declineReason  Why it was declined, in the admin's words; null for one not declined. The person is not told it.
     * @param  ?PersonNoShowBlock  $block  The block the no-show called for; null where it called for none. Given to a caller who reads blocks from registering.
     * @param  ?Registration  $record  The registration the permission of the block is asked of; null where the caller is to be given none of it.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public PersonSummary $person,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public RegistrationBlockRegistration $registration,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] #[Derived] public NoShowAppealStatus $status,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public string $reason,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public \DateTimeInterface $appealedAt,
        #[Visibility(VisibilityClass::Name)] public ?PersonSummary $declinedBy,
        #[Visibility(VisibilityClass::Name)] #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $declinedByIntegrationKeyId,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?\DateTimeInterface $declinedAt,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?string $declineReason,
        #[Visibility(VisibilityClass::Name)] #[ShownWith(Permission::EventsRegistrationBlockView)] #[Derived] public ?PersonNoShowBlock $block,
        private ?Registration $record = null,
    ) {}

    /**
     * The person whose no-show it is.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }

    /**
     * The registration the block's permission is asked of.
     */
    #[\Override]
    public function shownFor(): ?Registration
    {
        return $this->record;
    }
}
