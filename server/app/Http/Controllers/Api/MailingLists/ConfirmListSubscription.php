<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\MailingLists;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\MailingLists\MailingListSubscriptionConfirmed;
use App\Models\MailingLists\ListSubscriptionRequest;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Confirm a sign-up to a mailing list (MSG-3, MSG-5, SEC-32): called with the token the link in the
 * sign-up's email was exchanged for. The address is on the list from now on. Opening the link changed
 * nothing; this does.
 *
 * It acts on the one record the token was issued for, the request, which the permission function says the
 * caller reaches, and on nothing else. The request stops standing in the transaction that confirms it, so
 * the token stops with it and a later call is refused as a token that does not work; two calls at once
 * confirm once, the second answered with the subscription the first made. A request that ran out, or
 * whose list does not take sign-ups now, stops its token the same way.
 */
final readonly class ConfirmListSubscription
{
    /**
     * @param  ScopeSubjectResolver  $subjects  The record the caller's token was issued for.
     * @param  Authorizer  $permissions  Says whether the caller reaches it.
     * @param  ListSubscriptions  $subscriptions  Confirms it.
     */
    public function __construct(
        private ScopeSubjectResolver $subjects,
        private Authorizer $permissions,
        private ListSubscriptions $subscriptions,
    ) {}

    /**
     * Confirm it.
     *
     * @param  Request  $request  The request, which names the caller.
     * @return MailingListSubscriptionConfirmed|Refusal A refusal with code `notFound` where the token was
     *                                                  issued for no request, or for one that cannot be
     *                                                  confirmed now.
     */
    public function __invoke(Request $request): MailingListSubscriptionConfirmed|Refusal
    {
        $caller = Caller::of($request);
        $subject = $this->subjects->getSubject($caller);
        if (! $subject instanceof ListSubscriptionRequest || $this->permissions->checkRecord($caller, Permission::MessagesAddressSubscriptionMineConfirm, $subject) !== true) {
            return StandardRefusals::notFound();
        }
        $subscription = $this->subscriptions->confirm($subject);
        if ($subscription instanceof Refusal) {
            return $subscription;
        }

        return MailingListSubscriptionConfirmed::of($this->subscriptions->listOf($subscription), $subscription);
    }
}
