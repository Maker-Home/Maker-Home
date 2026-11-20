<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\Course;
use App\ApiClient\IdentifyPersonRequest;
use App\ApiClient\PermissionKey;
use App\ApiClient\Person;
use App\ApiClient\RefusalCode;
use App\Enums\ScanTone;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Events\RosterActions;
use App\Support\Admin\FormInput;
use App\Support\Portal\OnboardingFrom;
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
 *
 * For a caller drawn the tool by course, who does not list every person, the scan reads the courses the
 * first page is drawn by ({@see ShowOnboarding::coursesTaught()}), once: where exactly one is, the
 * person's page opens with that course in its address ({@see OnboardingFrom}); where more than one is,
 * it opens with no course, and the courses are kept for it under {@see ShowOnboardingPerson::SCAN_COURSES},
 * so that it draws a link to open the person for each. A refusal of the courses opens the page with no
 * course.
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
     * @param  CurrentPerson  $caller  Whether the caller lists every person, and their id.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private CurrentPerson $caller,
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
            return new RedirectResponse($this->urls->route('portal.onboarding.person', ['personId' => $found->id, ...$this->byCourse()]), 303);
        }
        if (in_array(RefusalCode::tryFrom($found->error->code), self::LEADING, true)) {
            return $this->outcome->refused($request, $found, 'identifyPerson', ShowOnboarding::SCANNED, $backTo);
        }
        $this->feedback->keep(ShowOnboarding::SCANNED, ['answer' => $this->refusals->forPerson($found, 'identifyPerson')->message, 'tone' => ScanTone::Refused->value]);

        return new RedirectResponse($backTo, 303);
    }

    /**
     * Where the caller is drawn the tool by course, the course the person's page opens with: the one
     * course that qualifies, as the address's field; with more than one, none, and the courses kept for
     * the page by id and name. Empty for a caller who lists every person.
     *
     * @return array<string, string>
     */
    private function byCourse(): array
    {
        if ($this->caller->holds(PermissionKey::MembersPersonList)) {
            return [];
        }
        $courses = ShowOnboarding::coursesTaught($this->api, $this->caller->id());
        if (! is_array($courses) || $courses === []) {
            return [];
        }
        if (count($courses) === 1) {
            return [OnboardingFrom::COURSE => $courses[0]->id];
        }
        $this->feedback->keep(ShowOnboardingPerson::SCAN_COURSES, array_combine(array_map(static fn (Course $course): string => $course->id, $courses), array_map(static fn (Course $course): string => $course->name, $courses)));

        return [];
    }
}
