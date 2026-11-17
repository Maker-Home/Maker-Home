<?php

declare(strict_types=1);

namespace App\Http\Resources\ServiceWaitlists;

use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Services\ServiceWaitlistEntryState;
use App\Http\Resources\Roles\PersonSummary;
use App\Http\Resources\Services\ServiceSummary;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * An entry on the waitlist of an extra service, as the API gives it (docs/design.md SVC-10): the service,
 * the person, where it stands and its position in line, the offer it holds, and how it ended with the
 * holding taking the service opened. To a caller who may list the holdings of services, also how many
 * offers it let run out. It is its person's account, given only to a caller who may see that class of the
 * person (SEC-10). Its state and its position are worked out when asked.
 */
final readonly class ServiceWaitlistEntry implements PersonRecordAnswer
{
    /**
     * @param  PublicId  $id  The entry's id.
     * @param  ServiceSummary  $service  The service it waits for.
     * @param  PersonSummary  $person  Whose it is.
     * @param  ServiceWaitlistEntryState  $state  Where it stands, by the first that fits: accepted or left, as it ended; closed, where the service is no longer offered; offered, while its offer's time is ahead; waiting.
     * @param  ?int  $position  Its place among the entries of its service not ended, by joining, the first being 1; null once it has ended.
     * @param  ?\DateTimeInterface  $offerExpiresAt  Until when a unit is held for it; null while none is offered.
     * @param  \DateTimeInterface  $createdAt  When it was made, which sets its place in line.
     * @param  ?\DateTimeInterface  $endedAt  When it ended; null while it stands.
     * @param  ?PublicId  $serviceHoldingId  The holding its person opened by taking the service; null for none.
     * @param  ?int  $offersMissed  How many offers it let run out, for a caller who may list the holdings of services; null for any other caller, until a field can declare the permission that shows it.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PublicId $id,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ServiceSummary $service,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public PersonSummary $person,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ServiceWaitlistEntryState $state,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?int $position,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $offerExpiresAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public \DateTimeInterface $createdAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?\DateTimeInterface $endedAt,
        #[Visibility(VisibilityClass::Account)] #[AlwaysPresent] public ?PublicId $serviceHoldingId,
        #[Visibility(VisibilityClass::Account)] public ?int $offersMissed,
    ) {}

    /**
     * The person it belongs to.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->person->id;
    }
}
