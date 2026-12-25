<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Http\Requests\MailingLists\SubscribeToMailingListRequest;
use App\Http\Resources\MailingLists\MailingListSignUpAsked;
use App\Jobs\MailingLists\SendSubscriptionConfirmation;
use App\Models\MailingLists\MailingList;
use App\Services\MailingLists\MailingListRepository;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Subscribe an address to a mailing list, once its owner confirms (MSG-3, SEC-14, SEC-16, W-57): the public's
 * sign-up. Nothing is added: the address's owner is sent an email that asks them to confirm, and the
 * address is on the list only once they press the button its link leads to.
 *
 * It answers the same way, and in the same time, whatever is on file: it reads nothing about the address
 * and pushes the work to a job, which sends the email where it can, so nobody learns whose address it is,
 * whether it is on the list, or whether it was sent anything. The first email to an address carries
 * nothing the caller typed, and each address is counted under the one count every email to a typed
 * address shares, so nobody can have the system mail an address over and over. A list that does not take
 * sign-ups from the public is not found. The idempotency key is required, so a sign-up sent twice is asked
 * once.
 */
final readonly class SubscribeToMailingList
{
    /**
     * @param  Dispatcher  $jobs  Pushes the job that sends the email, in the call's transaction.
     */
    public function __construct(private Dispatcher $jobs) {}

    /**
     * Ask.
     *
     * @param  SubscribeToMailingListRequest  $request  The address.
     * @param  MailingList  $mailingListId  The list the path names.
     * @return MailingListSignUpAsked|Refusal A refusal with code `notFound` for a list that does not take
     *                                        sign-ups from the public.
     */
    public function __invoke(SubscribeToMailingListRequest $request, MailingList $mailingListId): MailingListSignUpAsked|Refusal
    {
        if (! MailingListRepository::takesSignUps($mailingListId)) {
            return StandardRefusals::notFound();
        }
        $this->jobs->dispatch(new SendSubscriptionConfirmation($mailingListId->public_id, $request->address()));

        return new MailingListSignUpAsked($mailingListId->publicId());
    }
}
