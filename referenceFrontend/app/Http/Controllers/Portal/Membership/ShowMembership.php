<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PlanPeopleSection;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StandingWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/membership`: Manage membership (docs/design.md MEM-9, POR-6): the membership the portal tells
 * the standing of, from the person's own record (`readPerson`), with its standing, its plan and its last paid
 * day or the day it ends. One that renews offers "Cancel membership", which opens the page that says what
 * canceling means ({@see ShowCancelMembership}); one canceled says when it ends and offers "Keep membership"
 * ({@see ReactivateMembership}); one an admin gave says it does not renew; one that lapsed or ended offers to
 * join again; and a person with none is offered to become a member. The sentence that says what was done, or
 * the API's refusal, is drawn at the top. For the payer of a plan that covers more than one person it draws the
 * people on the plan, with Add a person, Send again and Remove ({@see PlanPeopleSection}).
 */
final readonly class ShowMembership
{
    /** The page's title. */
    public const string TITLE = 'Manage membership';

    /** The name of the forms that cancel and keep the membership, as their refusal names them. */
    public const string FORM = 'membership';

    /**
     * @param  PortalPerson  $person  Who is signed in, and their memberships.
     * @param  PortalAnswers  $answers  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  PlanPeopleSection  $planPeople  The people on the plan, for its payer.
     */
    public function __construct(
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private Session $session,
        private Factory $views,
        private PlanPeopleSection $planPeople,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the keys of a form refused.
     */
    public function __invoke(Request $request): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StandingWords::told($memberships) : null;

        return new Response($this->views->make('portal.membership.show', [
            'membership' => $told,
            'standing' => StandingWords::sentence($told),
            'refused' => $memberships instanceof Refusal ? $this->refusals->forPerson($memberships, 'readPerson') : null,
            'faults' => FormFaults::fromSession($this->session),
            'planPeople' => $this->planPeople->values($request, $told, true),
        ])->render());
    }
}
