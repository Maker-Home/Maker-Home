<?php

declare(strict_types=1);

namespace App\Jobs\Items;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Items\ItemWaitlists;
use App\Support\Audit\Actor;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;

/**
 * Every minute, offers the units free at each extra item to its waitlist (docs/design.md SVC-10): for
 * each item that has entries not ended, in a transaction of its own under the item's lock, it clears
 * the offers that ran out, counts each as missed and tells its person, and offers the units free to the
 * entries waiting ({@see ItemWaitlists::offer()}). It calls no outside system, and nothing it does decides
 * what is live or free, so a unit is offered within a minute of a person coming into good standing or a
 * take being undone. The waitlists' service provider schedules it.
 */
final readonly class OfferItemUnits implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'items.offerItemUnits';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Offers the units that came free at each extra service to the people on its waitlist, and passes on an offer that expired.';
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
     * Offer each item's units.
     *
     * @param  ItemWaitlists  $waitlists  Offers them.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(ItemWaitlists $waitlists, ActorContext $actors): void
    {
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static fn (): bool => $waitlists->runAll() >= 0);

            return;
        }
        $waitlists->runAll();
    }
}
