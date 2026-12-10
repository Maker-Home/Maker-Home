<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\People;

use App\Jobs\SignInPages\SendMessageAddressLink;
use App\Models\People\Person;
use App\Support\FirstParty\FirstPartyLanding;
use App\Support\SignInPages\SignInPagesQueue;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Request;

/**
 * Ask again for the link that confirms the address a person's messages go to (docs/design.md SEC-14,
 * R80): for an address whose link was lost, used up or ran out, so it can still be confirmed. While the
 * address is not known to be the person's (`emailConfirmed` on the person is false), a new link is sent
 * to it from the worker, and an older one keeps working; otherwise nothing is sent. The answer is the
 * same either way, and the same for an address another person signs in with, which is never sent one.
 * What one person can ask for is bounded by the day's number of asks (the setting
 * `messageAddressLinksPerPersonPerDay`): each ask for an address not yet confirmed is counted, whether a
 * link is sent or not, and a try of the same ask again after a transport could not take it is not
 * counted again. What one address can be sent is bounded by the cap on an address nobody confirmed
 * (NTF-7). The link lands on the first-party frontend that made the call (API-13).
 */
final readonly class SendEmailConfirmationLink
{
    /**
     * @param  Dispatcher  $jobs  Pushes the job that sends the link.
     * @param  SignInPagesQueue  $queue  The queue it goes on.
     * @param  FirstPartyLanding  $landing  The frontend the link lands on.
     */
    public function __construct(
        private Dispatcher $jobs,
        private SignInPagesQueue $queue,
        private FirstPartyLanding $landing,
    ) {}

    /**
     * Push the job that sends the link, in the call's transaction.
     *
     * @param  Request  $request  The call.
     * @param  Person  $personId  The person the path named, whom the caller reaches.
     */
    public function __invoke(Request $request, Person $personId): null
    {
        $this->jobs->dispatch((new SendMessageAddressLink($personId->public_id, $this->landing->of($request)))->onQueue($this->queue->name));

        return null;
    }
}
