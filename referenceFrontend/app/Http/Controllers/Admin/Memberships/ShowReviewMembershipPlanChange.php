<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PreviewMembershipPlanChangeRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/memberships/{membershipId}/plan/{planId}`: Review a change of a member's plan before it is made
 * (docs/design.md MEM-7, PAY-39, PAY-41, `readMembership`, `previewMembershipPlanChange`, which writes nothing):
 * for a move up or a plan of the same price, what the payer is charged today with its two lines, and the next
 * renewal; for a move down, its two lines and its two ways, the end of the paid term with no refund or now with
 * what it gives back, one of which the admin chooses. Confirm sends it ({@see ChangeMembershipPlan}), with an
 * idempotency key; the API asks the admin for a recent reauthentication, and the permission to charge an
 * invoice where the change charges the payer now. Where the API refuses the change, its words stand in place of
 * the review and there is no Confirm. */
final readonly class ShowReviewMembershipPlanChange
{
    /** The page's title. */
    public const string TITLE = 'Review';

    /** The name of the page's form, for a refusal shown at the top. */
    public const string FORM = 'planChange';

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $membershipId  The membership's id, from the path.
     * @param  string  $planId  The plan to move to, from the path.
     */
    public function __invoke(Request $request, string $membershipId, string $planId): Response
    {
        $membership = $this->api->readMembership($membershipId);
        if ($membership instanceof Refusal) {
            return $this->pages->refusedPage($membership, 'readMembership', self::TITLE);
        }
        $preview = $this->api->previewMembershipPlanChange($membershipId, new PreviewMembershipPlanChangeRequest($planId));

        return new Response($this->views->make('admin.memberships.reviewPlanChange', [
            'membership' => $membership,
            'planId' => $planId,
            'preview' => $preview instanceof Refusal ? null : $preview,
            'refused' => $preview instanceof Refusal ? $this->refusals->forPerson($preview, 'previewMembershipPlanChange') : null,
            'faults' => FormFaults::fromSession($this->session),
            'changeKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
