<?php

declare(strict_types=1);

namespace App\Jobs\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Registrations\Waitlists;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;

/**
 * Every minute, offers the seats free at each session to its waitlist (docs/design.md EVT-31): for each
 * session that has places not ended and still takes registrations, in a transaction of its own under the
 * session's lock, it clears the offers that ran out and passes them on, clears the shared offers that no
 * longer fit, offers from the top, and sends each reminder due ({@see Waitlists::run()}). It calls no
 * outside system, and nothing it does decides what is live or free, so a seat is offered within a minute of
 * coming free. The registrations part schedules it from its service provider.
 */
final readonly class OfferWaitlistSeats implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'registrations.offerWaitlistSeats';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Offers the seats that came free at each event to the people on its waitlist, and reminds them before an offer expires.';
    }

    /**
     * It takes none.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  None.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self;
    }

    /**
     * Offer each session's seats.
     *
     * @param  Waitlists  $waitlists  Offers them.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(Waitlists $waitlists, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static fn (): bool => $waitlists->runAll() >= 0);

            return;
        }
        $waitlists->runAll();
    }
}
