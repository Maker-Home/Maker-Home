<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiPool;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Join\ReasonToJoin;
use App\Support\Join\YearlySaving;
use App\Support\Portal\VersionBody;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /join`: the Become a member page, the first page of joining online (docs/design.md MEM-4), open to
 * anyone. Under its head, with a line that names signing among the steps only where joining asks an
 * agreement, it draws what membership includes, the organization's reasons to join (POR-18,
 * {@see ReasonToJoin}); the plans the public can buy, as `listPlans` gives them to the caller, every page of
 * it read, each with what it costs, how often, who it covers and what it is, what a yearly plan saves over
 * the monthly plan of the same cover ({@see YearlySaving}), and a button that chooses it; the steps of
 * joining; and the organization's words about membership, Markdown drawn as a document's text is. A plan
 * that needs an admin's approval is shown with a sentence that says how to apply, and no button, since it is
 * not joined online yet. A plan the public cannot buy, which only an admin is given, is not drawn. Where the
 * plans cannot be read, the API's refusal is drawn in its own words. A member's referral link
 * (`/join?referral=CODE`) carries its code on to each plan's button while the organization offers referrals
 * ({@see JoinReferral}); otherwise it is dropped.
 */
final readonly class ShowPlans
{
    /** The page's title. */
    public const string TITLE = 'Become a member';

    /** The small line above the title. */
    public const string EYEBROW = 'Membership';

    /** The line under the title where joining asks an agreement. */
    public const string LEAD_SIGNING = 'Choose a plan, give your details, sign and pay. You are a member as soon as you have paid.';

    /** The line under the title where joining asks no agreement. */
    public const string LEAD = 'Choose a plan, give your details and pay. You are a member as soon as you have paid.';

    /** The plans a page of the list holds, the largest the API gives (API-5). */
    public const int PAGE_SIZE = 200;

    /** The most pages of plans read, more than any organization has. */
    private const int MOST_PAGES = 10;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout, and its time zone.
     * @param  JoiningAgreements  $agreements  Whether joining asks an agreement.
     * @param  ClockInterface  $clock  Today.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
        private JoiningAgreements $agreements,
        private ClockInterface $clock,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the referral code its address may carry.
     */
    public function __invoke(Request $request): Response
    {
        $plans = $this->plans();
        $bought = $plans instanceof Refusal ? [] : array_values(array_filter($plans, static fn (Plan $plan): bool => $plan->publicCanBuy));
        $about = $this->organization->organization()?->aboutMembership;

        return new Response($this->views->make('public.join.plans', [
            'organizationName' => $this->organization->name(),
            'asksAgreements' => JoinSteps::asksAgreements($this->agreements, $this->organization, $this->clock),
            'reasons' => ReasonToJoin::lines($this->organization->organization()?->reasonsToJoin),
            'plans' => $bought,
            'savings' => array_combine(array_map(static fn (Plan $plan): string => $plan->id, $bought), array_map(static fn (Plan $plan): ?int => YearlySaving::percent($plan, $bought), $bought)),
            'savesAny' => YearlySaving::any($bought),
            'about' => $about === null || trim($about) === '' ? null : VersionBody::description($about),
            'refusal' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans') : null,
            'referralCode' => JoinReferral::fromAddress($request, $this->organization),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * Every plan, each page of the list read in turn, or the refusal of the page that was refused.
     *
     * @return list<Plan>|Refusal
     */
    private function plans(): array|Refusal
    {
        $plans = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $this->pool->listPlans($cursor, self::PAGE_SIZE)->answer();
            if ($page instanceof Refusal) {
                return $page;
            }
            $plans = [...$plans, ...$page->items];
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MOST_PAGES);

        return $plans;
    }
}
