<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\PreviewMembershipPlanChangeRequest;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StandingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/membership/plan/{planId}`: Review a change of plan before it is made (docs/design.md MEM-7,
 * PAY-39, `previewMembershipPlanChange`, which writes nothing): for a dearer plan of the same term length, "You
 * pay $8.00 today" with the credit for the days left on the plan they are on and the charge for the new plan
 * over the same days; for any other, the day the plan changes and that nothing is charged today; then the next
 * renewal. Confirm sends the change as it was shown ({@see ChangeMembershipPlan}), with an idempotency key, so a
 * second press makes it once. Where the API refuses the change, the page says so in its words and offers no
 * Confirm. A person with no membership is led back to Manage membership.
 */
final readonly class ShowReviewPlanChange
{
    /** The page's title. */
    public const string TITLE = 'Review';

    /** The name of the page's form, for a refusal shown at the top. */
    public const string FORM = 'planChange';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in, and their memberships.
     * @param  PortalAnswers  $answers  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  Manage membership.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $planId  The plan to move to, from the path.
     */
    public function __invoke(Request $request, string $planId): Response|RedirectResponse
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StandingWords::told($memberships) : null;
        if ($told === null) {
            return new RedirectResponse($this->urls->route('portal.membership'), 303);
        }
        $preview = $this->api->previewMembershipPlanChange($told->id, new PreviewMembershipPlanChangeRequest($planId));

        return new Response($this->views->make('portal.membership.review', [
            'membership' => $told,
            'planId' => $planId,
            'preview' => $preview instanceof Refusal ? null : $preview,
            'refused' => $preview instanceof Refusal ? $this->refusals->forPerson($preview, 'previewMembershipPlanChange') : null,
            'faults' => FormFaults::fromSession($this->session),
            'changeKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
