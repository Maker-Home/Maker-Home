<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /join/plans/{planId}`: the plan chosen and the form that starts joining on it (docs/design.md
 * MEM-4, D224, `readPlan`), under the organization's name, with what the plan is. A visitor gives what `startMembershipPurchase` asks, their name, email address
 * and date of birth, and may add their phone, postal address and emergency contact; a way to sign in
 * stands above the form for a person who has an account. A person signed in gives nothing: they join as
 * themselves, with what is on their record, by one press. A refusal of the form is drawn above it in the
 * server's words, with each field at fault marked and what was typed put back; an address on file offers
 * the way to sign in and come back here. A person signed in whose record holds no date of birth is asked
 * it, read from their own record, and nothing else. A visitor who pressed "Change it" on the purchase's
 * page finds the address they typed put back. A plan that needs an admin's approval, or that the public
 * cannot buy, says so and draws no form. A plan the server does not have is the not-found page; one it
 * refuses the caller, such as a plan not sold online to a visitor, draws the refusal in the server's words.
 * While the organization offers referrals the form holds the field "Referral code (optional)", filled with
 * the code a member's link carried here ({@see JoinReferral}); while it does not, no field is drawn.
 */
final readonly class ShowPlan
{
    /** The name of the page's form, as its refusal names it. */
    public const string FORM = 'join';

    /** The session key of the address put back by "Change it", flashed for this page. */
    public const string EMAIL_PUT_BACK = 'joinEmailPutBack';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  SignedInSession  $signedIn  Whether a person is signed in here.
     * @param  PortalPerson  $person  The record of the person signed in, for whether it holds a date of birth.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout, and its time zone.
     * @param  JoiningAgreements  $agreements  Whether joining asks an agreement, for the steps.
     * @param  ClockInterface  $clock  Today.
     * @param  IdempotencyKeys  $keys  The key the form sends once.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private SignedInSession $signedIn,
        private PortalPerson $person,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
        private JoiningAgreements $agreements,
        private ClockInterface $clock,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a form refused.
     * @param  string  $planId  The plan's id.
     *
     * @throws NotFoundHttpException When the server has no such plan.
     */
    public function __invoke(Request $request, string $planId): Response
    {
        $this->access->token();
        $plan = $this->pool->readPlan($planId)->answer();
        $refusal = $plan instanceof Refusal ? $this->refusals->forPerson($plan, 'readPlan') : null;
        if ($refusal?->knownCode() === RefusalCode::NotFound) {
            throw new NotFoundHttpException;
        }

        $signedIn = $this->signedIn->isSignedIn();
        $record = $signedIn && ! $plan instanceof Refusal ? $this->person->record() : null;
        $putBack = (new AdminFeedback($this->session))->kept(self::EMAIL_PUT_BACK)['email'] ?? null;

        return new Response($this->views->make('public.join.plan', [
            'organizationName' => $this->organization->name(),
            'plan' => $plan instanceof Refusal ? null : $plan,
            'asksAgreements' => ! $plan instanceof Refusal && $plan->publicCanBuy && ! $plan->needsApproval && JoinSteps::asksAgreements($this->agreements, $this->organization, $this->clock),
            'readRefusal' => $refusal,
            'signedIn' => $signedIn,
            'asksDateOfBirth' => $record instanceof Person && $record->dateOfBirth === null,
            'emailPutBack' => is_string($putBack) ? $putBack : null,
            'faults' => FormFaults::fromSession($this->session),
            'form' => self::FORM,
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'returnTo' => $request->getPathInfo(),
            'referralsOn' => JoinReferral::offered($this->organization),
            'referralCode' => JoinReferral::fromAddress($request, $this->organization),
        ])->render(), $refusal === null ? 200 : AdminResponses::statusOf($refusal), ['Cache-Control' => 'no-store, private']);
    }
}
