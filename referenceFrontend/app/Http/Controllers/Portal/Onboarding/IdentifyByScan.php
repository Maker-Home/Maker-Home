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
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/scan`: a member's badge scanned on the first page of onboarding (docs/design.md
 * MEM-22, POR-12), which finds the person it belongs to (`identifyPerson`) and goes to their page. A code
 * the server refuses goes back to the first page with the server's words for the scan panel's answer
 * line, in the refused tone, kept under {@see ShowOnboarding::SCANNED}; a refusal that asks for the second
 * factor, a reauthentication or a new sign-in goes back as every form's does ({@see FormOutcome}). The
 * code is a credential: it is passed on in the call's body and kept nowhere, never flashed back as old
 * input (App\Support\SecretFields), and it is never sent again, since the server uses it once.
 */
final readonly class IdentifyByScan
{
    /** The refusals that lead somewhere: the second factor, a reauthentication, signing in again. */
    private const array LEADING = [RefusalCode::SecondFactorNeeded, RefusalCode::ReauthenticationNeeded, RefusalCode::SignInNeeded];

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page, with the dialog where one is needed.
     * @param  AdminFeedback  $feedback  Where the scan's answer is kept for the next page.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it, the developer's message logged.
     * @param  UrlGenerator  $urls  The first page and the person's.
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
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.onboarding');
        $code = FormInput::text($request, RosterActions::CREDENTIAL);
        if ($code === '') {
            return new RedirectResponse($backTo, 303);
        }
        $found = $this->api->identifyPerson(new IdentifyPersonRequest($code));
        if ($found instanceof Person) {
            return new RedirectResponse($this->urls->route('portal.onboarding.person', ['personId' => $found->id]), 303);
        }
        if (in_array(RefusalCode::tryFrom($found->error->code), self::LEADING, true)) {
            return $this->outcome->refused($request, $found, 'identifyPerson', ShowOnboarding::SCANNED, $backTo);
        }
        $this->feedback->keep(ShowOnboarding::SCANNED, ['answer' => $this->refusals->forPerson($found, 'identifyPerson')->message, 'tone' => ScanTone::Refused->value]);

        return new RedirectResponse($backTo, 303);
    }
}
