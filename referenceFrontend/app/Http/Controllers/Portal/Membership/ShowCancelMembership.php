<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\Plan;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemList;
use App\ApiClient\RecurringItemState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\MembershipWords;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\MembershipChoices;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StandingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /portal/membership/cancel`: what canceling the membership means, before it is done (docs/design.md
 * MEM-9, SVC-5): the day it would end, its last paid day while it is in good standing and today otherwise,
 * and that nothing more is charged; the extra services the person still holds, which the person's record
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
     * @param  PortalAnswers  $answers  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  Billing.
     * @param  Factory  $views  Blade.
     * @param  ApiPool  $pool  The plan, read only where the first term waits, for the day a term from today ends.
     * @param  OrganizationTime  $organization  Today, in the organization's time zone.
     */
    public function __construct(
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
        private ApiPool $pool,
        private OrganizationTime $organization,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $this->person->draws(PersonInclude::RecurringItems);
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StandingWords::told($memberships) : null;
        if ($told === null || ! MembershipChoices::mayCancel($told)) {
            return new RedirectResponse($this->urls->route('portal.payments'), 303);
        }
        $holdings = $this->person->included(PersonInclude::RecurringItems, RecurringItemList::class)
            ?? new ShownRefusal(RefusalCode::PermissionMissing->value, 'You do not have permission to see your extra services.');

        // A first term that waits starts today on a cancel, so the membership ends a term on (MEM-24).
        $firstTermEnds = null;
        if (MembershipChoices::firstTermWaits($told)) {
            $plan = $this->pool->readPlan($told->plan->id)->answer();
            $firstTermEnds = $plan instanceof Plan ? MembershipWords::termLastDay($plan->term, (new \DateTimeImmutable('now', $this->organization->zone()))->format('Y-m-d')) : null;
        }

        return new Response($this->views->make('portal.membership.cancel', [
            'membership' => $told,
            'firstTermEnds' => $firstTermEnds,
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
