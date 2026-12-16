<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonDateOfBirthRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/onboarding/{personId}/date-of-birth`: the person's date of birth, read off their ID, on the
 * agreement's step of their onboarding where no age is on record (docs/design.md MEM-22, AGE-1, AGR-8,
 * `changePersonDateOfBirth`): saves it on the person and goes back to their page, whose steps are drawn
 * again for it, a person under 18 signing their own part and a parent or guardian theirs. The day is sent as
 * typed; nothing is checked here that the API checks. A refusal goes back there too, drawn in the step's row
 * in the server's words, with the field marked. It goes with the version tag of the person the step was drawn
 * with ({@see RecordTags}).
 */
final readonly class SaveOnboardingDateOfBirth
{
    /** The day's field, as the operation names it. */
    public const string FIELD = 'dateOfBirth';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the person's page.
     * @param  UrlGenerator  $urls  The person's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form, with the day.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $page = $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePersonDateOfBirth', ShowOnboardingPerson::AGE_FORM, $page);
        }
        $typed = FormInput::text($request, self::FIELD);
        $changed = $this->api->changePersonDateOfBirth($personId, new ChangePersonDateOfBirthRequest(dateOfBirth: $typed === '' ? null : $typed), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePersonDateOfBirth', ShowOnboardingPerson::AGE_FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Date of birth saved');
    }
}
