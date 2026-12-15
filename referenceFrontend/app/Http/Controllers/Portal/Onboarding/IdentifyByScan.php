<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\IdentifyPersonRequest;
use App\ApiClient\Person;
use App\ApiClient\Program;
use App\ApiClient\RefusalCode;
use App\Enums\ScanTone;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Sessions\RosterActions;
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
 * For a caller drawn the tool by program, who does not list every person, the scan reads the programs the
 * first page is drawn by ({@see ShowOnboarding::programsTaught()}), once: where exactly one is, the
 * person's page opens with that program in its address ({@see OnboardingFrom}); where more than one is,
 * it opens with no program, and the programs are kept for it under {@see ShowOnboardingPerson::SCAN_PROGRAMS},
 * so that it draws a link to open the person for each. A refusal of the programs opens the page with no
 * program.
 */
final readonly class IdentifyByScan
{
    /** The refusals that lead somewhere: the second factor, a reauthentication, signing in again. */
    private const array LEADING = [RefusalCode::SecondFactorNeeded, RefusalCode::ReauthenticationNeeded, RefusalCode::SignInNeeded];

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page, with the dialog where one is needed.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it, the developer's message logged.
     * @param  UrlGenerator  $urls  The first page and the person's.
     * @param  CurrentPerson  $caller  Whether the caller lists every person, and their id.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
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
            return $this->outcome->showKept($backTo);
        }
        $found = $this->api->identifyPerson(new IdentifyPersonRequest($code));
        if ($found instanceof Person) {
            return $this->outcome->showKept($this->urls->route('portal.onboarding.person', ['personId' => $found->id, ...$this->byProgram()]));
        }
        if (in_array(RefusalCode::tryFrom($found->error->code), self::LEADING, true)) {
            return $this->outcome->refused($request, $found, 'identifyPerson', ShowOnboarding::SCANNED, $backTo);
        }
        $this->outcome->keep(ShowOnboarding::SCANNED, ['answer' => $this->refusals->forPerson($found, 'identifyPerson')->message, 'tone' => ScanTone::Refused->value]);

        return $this->outcome->showKept($backTo);
    }

    /**
     * Where the caller is drawn the tool by program, the program the person's page opens with: the one
     * program that qualifies, as the address's field; with more than one, none, and the programs kept for
     * the page by id and name. Empty for a caller who lists every person.
     *
     * @return array<string, string>
     */
    private function byProgram(): array
    {
        if ($this->caller->mayCall('identifyPerson')) {
            return [];
        }
        $programs = ShowOnboarding::programsTaught($this->api, $this->caller->id());
        if (! is_array($programs) || $programs === []) {
            return [];
        }
        if (count($programs) === 1) {
            return [OnboardingFrom::PROGRAM => $programs[0]->id];
        }
        $this->outcome->keep(ShowOnboardingPerson::SCAN_PROGRAMS, array_combine(array_map(static fn (Program $program): string => $program->id, $programs), array_map(static fn (Program $program): string => $program->name, $programs)));

        return [];
    }
}
