<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\ReplacementForInput;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Purchases\KeptPurchase;
use App\Services\Purchases\PurchaseSessions;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /join/plans/{planId}/purchases`: the press that starts joining on a plan (docs/design.md MEM-4,
 * D224, `startMembershipPurchase`), sent once under the form's idempotency key. A visitor's details go as
 * typed ({@see JoinInput}), the email address once, as typed first. A visitor types the address twice,
 * and two that differ, compared after trimming and without regard to letter case after the @, are
 * refused in place before anything is sent. A person signed in sends nothing and joins as themselves, but the date of
 * birth the form asked where their record holds none. Where this browser keeps an earlier joining of
 * the same plan that a visitor started, its id and secret go with the press, so the server lets that
 * one go, and this browser forgets it once the new one is opened. Nothing is charged and nothing is made
 * of the person yet: the server opens a purchase, whose secret this browser's session keeps
 * ({@see PurchaseSessions}), and the browser goes on to the first agreement to sign, or to the purchase's
 * own page where none is asked. A refusal goes back to the plan's page in the server's words,
 * with what was typed put back. A referral code typed or carried is sent with the rest, while the
 * organization offers referrals, and dropped while it does not ({@see JoinReferral}).
 */
#[RespondsWith(PageReason::FlowStep)]
final readonly class StartJoining
{
    /** The field of the email address typed a second time. */
    public const string CONFIRM_EMAIL_FIELD = 'emailConfirmation';

    /** What the form says where the two email addresses typed differ. */
    public const string EMAILS_DIFFER = 'The two email addresses do not match.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  SignedInSession  $signedIn  Whether a person is signed in here.
     * @param  PurchaseSessions  $purchases  The purchases this session started.
     * @param  FormOutcome  $outcome  Back to the plan's page with a refusal.
     * @param  UrlGenerator  $urls  The pages.
     * @param  OrganizationTime  $organization  Whether the organization offers referrals, for the referral code.
     */
    public function __construct(
        private ApiClient $api,
        private SignedInSession $signedIn,
        private PurchaseSessions $purchases,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private OrganizationTime $organization,
    ) {}

    /**
     * Start joining.
     *
     * @param  Request  $request  The form.
     * @param  string  $planId  The plan, from the path.
     */
    public function __invoke(Request $request, string $planId): RedirectResponse
    {
        $onRecord = $this->signedIn->isSignedIn();
        $backTo = $this->urls->route('join.plan', ['planId' => $planId], false);
        if (! $onRecord && self::comparable(FormInput::text($request, 'email')) !== self::comparable(FormInput::text($request, self::CONFIRM_EMAIL_FIELD))) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, self::EMAILS_DIFFER, 'The email address and its confirmation differ.', [self::CONFIRM_EMAIL_FIELD => self::EMAILS_DIFFER], null, null, null, null, null, null, null, null, null, null, null, null)), 'startMembershipPurchase', ShowPlan::FORM, $backTo);
        }
        $replacing = $onRecord ? null : $this->purchases->latestOfPlan($planId);
        $input = new JoinInput($request, JoinReferral::fromForm($request, $this->organization));
        $asked = $onRecord ? $input->asYourself() : $input->start($replacing === null ? null : new ReplacementForInput($replacing->id, $replacing->secret));
        $started = $this->api->startMembershipPurchase(
            $planId,
            $asked,
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'startMembershipPurchase', ShowPlan::FORM, $backTo);
        }
        if ($replacing !== null) {
            $this->purchases->forget($replacing->id, JoinSteps::purchasePage($this->urls, $replacing->id));
        }
        $this->purchases->keep(new KeptPurchase($started->purchase->id, $started->secret, $onRecord, $onRecord || ! is_string($asked->email) ? null : $asked->email, $planId));

        return new RedirectResponse(JoinSteps::next($this->urls, $started->purchase), 303);
    }

    /**
     * An email address as two typings of it are compared: trimmed, and the part from the @ on in lower
     * case, since letter case matters only before it.
     *
     * @param  string  $typed  The address as typed.
     */
    private static function comparable(string $typed): string
    {
        $typed = trim($typed);
        $at = strrpos($typed, '@');

        return $at === false ? $typed : substr($typed, 0, $at).strtolower(substr($typed, $at));
    }
}
