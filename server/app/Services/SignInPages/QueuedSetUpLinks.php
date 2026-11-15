<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SignInPages\SetUpLinks;
use App\Jobs\SignInPages\SendSetUpLink;
use App\Models\People\Person;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * The set-up links of the sign-in pages (docs/design.md MEM-4, W-4): asking pushes {@see SendSetUpLink},
 * which makes the link and sends it, so the ask commits with the caller's change or not at all.
 */
final readonly class QueuedSetUpLinks implements SetUpLinks
{
    /**
     * @param  Dispatcher  $jobs  Pushes the job.
     * @param  SignInPagesQueue  $queue  The queue it goes on.
     */
    public function __construct(
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
    ) {}

    /**
     * Push the job that sends the person their set-up link.
     *
     * @param  Person  $person  The person, who has a sign-in address.
     */
    #[\Override]
    public function send(Person $person): void
    {
        $this->jobs->dispatch((new SendSetUpLink($person->public_id))->onQueue($this->queue->name));
    }
}
