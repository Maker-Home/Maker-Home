<?php

declare(strict_types=1);

namespace App\Http\Resources\NoShows;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\Permission;
use App\Enums\NoShows\NoShowAppealState;
use App\Http\Resources\Reference;
use App\Models\Registrations\Registration;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An appeal of a no-show, as the API gives it (EVT-22): the person, the no-show and its
 * session, where the appeal stands, the person's words and when they appealed, who declined it, when and
 * why, and the block the no-show called for, which only a caller who reads blocks is given. It is its
 * person's record, given only to a caller who may see that person's name (SEC-10).
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'pending', 'reason' => 'I canceled by phone the day before.', 'appealedAt' => '2030-05-04T18:30:00Z', 'declinedAt' => null, 'declineReason' => null])]
final readonly class NoShowAppeal implements PersonRecordResource, ShownForRecord
{
    /**
     * @param  PublicId  $id  The appeal's id.
     * @param  Reference  $person  Whose no-show it is.
     * @param  RegistrationBlockRegistration  $registration  The no-show appealed, its session and the day the session ended.
     * @param  NoShowAppealState  $state  Waiting, granted (the no-show excused or its block ended early at or after the appeal), declined, or withdrawn (the no-show stopped counting otherwise).
     * @param  string  $reason  Why, in the person's words.
     * @param  \DateTimeInterface  $appealedAt  When it was made.
     * @param  ?Reference  $declinedBy  Who declined it; null for one not declined. Left out for a caller who may not see that admin's name, as who decided a block is.
     * @param  ?Reference  $declinedByIntegrationKey  The integration key that declined it, where a key did; null otherwise.
     * @param  ?\DateTimeInterface  $declinedAt  When it was declined; null for one not declined.
     * @param  ?string  $declineReason  Why it was declined, in the admin's words; null for one not declined. The person is not told it.
     * @param  ?PersonNoShowBlock  $block  The block the no-show called for; null where it called for none. Given to a caller who reads blocks from registering.
     * @param  ?Registration  $record  The registration the permission of the block is asked of; null where the caller is to be given none of it.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] #[References('person')] public Reference $person,
        #[AlwaysPresent] public RegistrationBlockRegistration $registration,
        #[AlwaysPresent] #[Derived] public NoShowAppealState $state,
        #[AlwaysPresent] public string $reason,
        #[AlwaysPresent] public \DateTimeInterface $appealedAt,
        #[References('person')] public ?Reference $declinedBy,
        #[References('integrationKey')] public ?Reference $declinedByIntegrationKey,
        #[AlwaysPresent] public ?\DateTimeInterface $declinedAt,
        #[AlwaysPresent] public ?string $declineReason,
        #[ShownWith(Permission::EventsRegistrationBlockView)] #[Derived] public ?PersonNoShowBlock $block,
        private ?Registration $record = null,
    ) {}

    /**
     * The person whose no-show it is.
     */
    #[\Override]
    public function personId(): PublicId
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
