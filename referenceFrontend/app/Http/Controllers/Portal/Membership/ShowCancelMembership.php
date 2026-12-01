<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\RecurringItem;
use App\ApiClient\RecurringItemState;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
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
 * and that nothing more is charged; the extra services the person still holds, from
 * `listPersonRecurringItems`, which stop renewing once the membership ends; then "Cancel membership", which
 * sends it ({@see CancelMembership}), and "Keep membership", which leads back with nothing done. A membership
 * that cannot be canceled, or none, leads back to Billing, where the membership's card is.
 */
final readonly class ShowCancelMembership
{
    /** The page's title. */
    public const string TITLE = 'Cancel membership';

    /** How many of the person's extra services are read: one page, more than a person holds. */
    public const int HOLDINGS_READ = 50;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in, and their memberships.
     * @param  PortalAnswers  $answers  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  Billing.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StandingWords::told($memberships) : null;
        if ($told === null || ! MembershipChoices::mayCancel($told)) {
            return new RedirectResponse($this->urls->route('portal.payments'), 303);
        }
        $holdings = $this->pool->listPersonRecurringItems($record->id, null, self::HOLDINGS_READ)->answer();

        return new Response($this->views->make('portal.membership.cancel', [
            'membership' => $told,
            'lastDay' => MembershipChoices::lastDayIfCanceled($told),
            'holdings' => $holdings instanceof Refusal ? [] : array_values(array_filter($holdings->items, static fn (RecurringItem $holding): bool => in_array($holding->state, [RecurringItemState::Active, RecurringItemState::Grace], true))),
            'holdingsRefused' => $holdings instanceof Refusal ? $this->refusals->forPerson($holdings, 'listPersonRecurringItems') : null,
        ])->render());
    }
}
