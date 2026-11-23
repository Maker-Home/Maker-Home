<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\IdentifyPersonRequest;
use App\ApiClient\Person;
use App\ApiClient\RefusalCode;
use App\Enums\ScanTone;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Events\RosterActions;
use App\Support\Admin\FormInput;
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/{personId}/badgeScans`: Scan badge, on the step of a credential that accepts a QR
 * badge (docs/design.md MEM-22, CERT-15, ACC-28): the member's badge read with the camera, as the first page's
 * scan reads one (`identifyPerson`), which uses the code once and so puts a use of the badge on record, the
 * use the requirement asks. Where the badge is this person's, the step's panel says so and the step reads as
 * done; where it is another person's, "That badge is someone else's."; a code the server refuses, in the
 * server's words. Each answer is kept for the person's page under {@see ShowOnboardingPerson::BADGE_SCANNED},
 * in the tone of the kit's scan panel; a refusal that asks for the second factor, a reauthentication or a new
 * sign-in goes back as every form's does ({@see FormOutcome}). The code is a credential: it is passed on in
 * the call's body and kept nowhere, never flashed back as old input (App\Support\SecretFields), and never sent
 * again, since the server uses it once.
 */
final readonly class ScanBadge
{
    /** The refusals that lead somewhere: the second factor, a reauthentication, signing in again. */
    private const array LEADING = [RefusalCode::SecondFactorNeeded, RefusalCode::ReauthenticationNeeded, RefusalCode::SignInNeeded];

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page, with the dialog where one is needed.
     * @param  AdminFeedback  $feedback  Where the scan's answer is kept for the person's page.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it, the developer's message logged.
     * @param  UrlGenerator  $urls  The person's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * The scan.
     *
     * @param  Request  $request  The form, with the code read.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]);
        $code = FormInput::text($request, RosterActions::CREDENTIAL);
        if ($code === '') {
            return new RedirectResponse($backTo, 303);
        }
        $found = $this->api->identifyPerson(new IdentifyPersonRequest($code));
        if ($found instanceof Person) {
            $this->feedback->keep(ShowOnboardingPerson::BADGE_SCANNED, $found->id === $personId
                ? ['answer' => 'The badge is '.$found->displayName.'\'s.', 'tone' => ScanTone::Accepted->value]
                : ['answer' => OnboardingWords::SOMEONE_ELSES_BADGE, 'tone' => ScanTone::Refused->value]);

            return new RedirectResponse($backTo, 303);
        }
        if (in_array(RefusalCode::tryFrom($found->error->code), self::LEADING, true)) {
            return $this->outcome->refused($request, $found, 'identifyPerson', ShowOnboardingPerson::BADGE_SCANNED, $backTo);
        }
        $this->feedback->keep(ShowOnboardingPerson::BADGE_SCANNED, ['answer' => $this->refusals->forPerson($found, 'identifyPerson')->message, 'tone' => ScanTone::Refused->value]);

        return new RedirectResponse($backTo, 303);
    }
}
