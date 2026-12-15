<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemList;
use App\ApiClient\RecurringItemState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\MembershipChoices;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StatusWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /portal/membership/cancel`: what canceling the membership means, before it is done (docs/design.md
 * MEM-9, SVC-5): the day it would end, its last paid day while it is in good standing and today otherwise,
 * and that nothing more is charged, or, for one whose first term waits for a program, that it ends now and the
 * first term's payment goes back (MEM-24); the extra services the person still holds, which the person's record
 * carries as its include `recurringItems`, in the one read, and which stop renewing once the membership
 * ends; then "Cancel membership", which sends it ({@see CancelMembership}), and "Keep membership", which
 * leads back with nothing done. A membership that cannot be canceled, or none, leads back to Billing, where
 * the membership's card is.
 */
final readonly class ShowCancelMembership
{
    /** The page's title. */
    public const string TITLE = 'Cancel membership';

    /**
     * @param  PortalPerson  $person  Who is signed in, and their memberships.
     * @param  PortalResponses  $responses  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  Billing.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $this->person->draws(PersonInclude::RecurringItems);
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StatusWords::told($memberships) : null;
        if ($told === null || ! MembershipChoices::mayCancel($told)) {
            return new RedirectResponse($this->urls->route('portal.payments'), 303);
        }
        $holdings = $this->person->included(PersonInclude::RecurringItems, RecurringItemList::class)
            ?? new ShownRefusal(RefusalCode::PermissionMissing->value, 'You do not have permission to see your extra services.');

        return new Response($this->views->make('portal.membership.cancel', [
            'membership' => $told,
            'lastDay' => MembershipChoices::lastDayIfCanceled($told),
            'holdings' => ! $holdings instanceof RecurringItemList ? [] : array_values(array_filter($holdings->items, static fn (RecurringItem $holding): bool => in_array($holding->state, [RecurringItemState::Active, RecurringItemState::Grace], true))),
            'holdingsRefused' => match (true) {
                $holdings instanceof Refusal => $this->refusals->forPerson($holdings, 'readPerson'),
                $holdings instanceof ShownRefusal => $holdings,
                default => null,
            },
        ])->render());
    }
}
