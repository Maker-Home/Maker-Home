<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\PreviewMembershipPlanChangeRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PlanChangeWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/memberships/{membershipId}/plan/{planId}`: Review a change of a member's plan before it is made
 * (docs/design.md MEM-7, PAY-39, PAY-41, `readMembership`, `previewMembershipPlanChange`, which writes nothing):
 * for a move up or a plan of the same price, what the payer is charged today with its two lines, and the next
 * renewal; for a move down, its two lines and its two ways, the end of the paid term with no refund or now with
 * what goes back to the payment method that paid and what stays as credit, one of which the admin chooses; now
 * is disabled where it would refund and the admin may not refund payments (SEC-59). Confirm sends it
 * ({@see ChangeMembershipPlan}) with the refund the preview showed and an idempotency key; the API asks the
 * admin for a recent reauthentication, and the permission to charge an invoice where the change charges the
 * payer now. Where the API refuses the change, its words stand in place of
 * the review and there is no Confirm. */
final readonly class ShowReviewMembershipPlanChange
{
    /** The page's title. */
    public const string TITLE = 'Review';

    /** The name of the page's form, for a refusal shown at the top. */
    public const string FORM = 'planChange';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  CurrentPerson  $access  What the admin may do.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private CurrentPerson $access,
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
        $this->access->token();
        $membership = $this->pool->readMembership($membershipId)->answer();
        if ($membership instanceof Refusal) {
            return $this->pages->refusedPage($membership, 'readMembership', self::TITLE);
        }
        $preview = $this->api->previewMembershipPlanChange($membershipId, new PreviewMembershipPlanChangeRequest($planId));
        $shown = $preview instanceof Refusal ? null : $preview;

        return new Response($this->views->make('admin.memberships.reviewPlanChange', [
            'membership' => $membership,
            'planId' => $planId,
            'preview' => $shown,
            'nowDisabled' => $shown !== null && PlanChangeWords::refunds($shown) && ! $this->access->mayCall('orderRefund'),
            'refused' => $preview instanceof Refusal ? $this->refusals->forPerson($preview, 'previewMembershipPlanChange') : null,
            'faults' => FormFaults::fromSession($this->session),
            'changeKey' => $this->keys->forForm($request, self::FORM),
        ])->render());
    }
}
