<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SignInPages\SetUpLinks;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\People\Person;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * The set-up links of the sign-in pages (docs/design.md MEM-4, W-4): asking pushes {@see SendSetUpLink},
 * which makes the link and sends it, so the ask commits with the caller's change or not at all; whether
 * one still works is read from the links made. The link lands on the first-party frontend whose call
 * caused it, a joining, an invitation or a person added to a plan, as the job carries its origin; one no
 * call caused lands on the frontend on file ({@see LinkLandings}).
 */
final readonly class QueuedSetUpLinks implements SetUpLinks
{
    /**
     * @param  Dispatcher  $jobs  Pushes the job.
     * @param  SignInPagesQueue  $queue  The queue it goes on.
     * @param  SignInLinks  $links  Whether a link made still works.
     * @param  FirstPartyLanding  $landing  The frontend whose call caused the link.
     */
    public function __construct(
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
        private SignInLinks $links,
        private FirstPartyLanding $landing,
    ) {}

    /**
     * Push the job that sends the person their set-up link.
     *
     * @param  Person  $person  The person, who has a sign-in address.
     */
    #[\Override]
    public function send(Person $person): void
    {
        $this->jobs->dispatch((new SendSetUpLink($person->public_id, $this->landing->current()))->onQueue($this->queue->name));
    }

    /**
     * Whether the person's set-up link is still on its way or can still be used.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function hasOutstandingLink(Person $person): bool
    {
        return $this->links->setUpOutstanding($person);
    }
}
