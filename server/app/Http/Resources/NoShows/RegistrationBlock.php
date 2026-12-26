<?php

declare(strict_types=1);

namespace App\Http\Resources\NoShows;

use App\Contracts\PersonRecordResource;
use App\Enums\NoShows\RegistrationBlockState;
use App\Http\Resources\Reference;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A block from registering for missed sessions, as the API gives it (EVT-21): the person,
 * where it stands, the no-show that called for it and that no-show's step now, how many days it runs and
 * from when until when, and who decided it, when, and who ended it early and why. While it waits, its days
 * and its end are what an approval would write now. It is its person's record, given only to a caller who
 * may see that person's name (SEC-10).
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'pending', 'noShowCount' => 3, 'days' => 30, 'startsAt' => '2030-05-04T18:30:00Z', 'endsAt' => '2030-06-03T04:00:00Z', 'decidedAt' => null, 'declineReason' => null, 'endReason' => null])]
final readonly class RegistrationBlock implements PersonRecordResource
{
    /**
     * @param  PublicId  $id  The block's id.
     * @param  Reference  $person  Who it blocks.
     * @param  RegistrationBlockState  $state  Waiting, declined, withdrawn, active (approved and holding now) or ended (approved and over).
     * @param  RegistrationBlockRegistration  $registration  The no-show that called for it.
     * @param  ?int  $noShowCount  That no-show's step on the person's ladder now; null where it does not count now.
     * @param  ?int  $days  How many days it runs: while it waits, what an approval would write now; once approved, what was written; null where declined or withdrawn, and while it waits where its no-show does not call for a block now.
     * @param  ?\DateTimeInterface  $startsAt  When it starts: while it waits, now; once approved, when it was approved; null where declined or withdrawn.
     * @param  ?\DateTimeInterface  $endsAt  When it ends, the start of a day where the organization is, the moment itself counting as over: while it waits, what an approval would write now; once approved, what was written, or when an admin ended it early; null where declined or withdrawn.
     * @param  ?Reference  $decidedBy  Who approved or declined it; null while it waits and where the system withdrew it. Left out for a caller who may not see that admin's name, as who registered a registration is.
     * @param  ?Reference  $decidedByIntegrationKey  The integration key that approved or declined it, where a key did; null otherwise.
     * @param  ?\DateTimeInterface  $decidedAt  When it was decided or withdrawn; null while it waits.
     * @param  ?string  $declineReason  Why it was declined, in the admin's words; null for any other.
     * @param  ?Reference  $endedBy  Who ended it early; null for one not ended early. Left out for a caller who may not see that admin's name.
     * @param  ?Reference  $endedByIntegrationKey  The integration key that ended it early, where a key did; null otherwise.
     * @param  ?string  $endReason  Why it was ended early, in the admin's words; null for one not ended early.
     */
    public function __construct(
        #[AlwaysPresent] public PublicId $id,
        #[AlwaysPresent] #[References('person')] public Reference $person,
        #[AlwaysPresent] #[Derived] public RegistrationBlockState $state,
        #[AlwaysPresent] public RegistrationBlockRegistration $registration,
        #[AlwaysPresent] #[Derived] public ?int $noShowCount,
        #[AlwaysPresent] #[Derived] public ?int $days,
        #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $startsAt,
        #[AlwaysPresent] #[Derived] public ?\DateTimeInterface $endsAt,
        #[References('person')] public ?Reference $decidedBy,
        #[References('integrationKey')] public ?Reference $decidedByIntegrationKey,
        #[AlwaysPresent] public ?\DateTimeInterface $decidedAt,
        #[AlwaysPresent] public ?string $declineReason,
        #[References('person')] public ?Reference $endedBy,
        #[References('integrationKey')] public ?Reference $endedByIntegrationKey,
        #[AlwaysPresent] public ?string $endReason,
    ) {}

    /**
     * The person blocked.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->person->id;
    }
}
