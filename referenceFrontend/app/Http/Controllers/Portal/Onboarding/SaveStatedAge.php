<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonRequest;
use App\ApiClient\Refusal;
use App\ApiClient\StatedAge;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/onboarding/{personId}/statedAge`: 18 or older and Under 18 on step 1 of a person's
 * onboarding, where no age is on record (docs/design.md MEM-22, AGR-8, `changePerson`'s `statedAge`):
 * saves the answer on the person and goes back to their page, whose steps are drawn again for it, a
 * person under 18 signing their own part and a parent or guardian theirs. A refusal goes back there too,
 * drawn in the step's row in the server's words. A form that sends neither answer saves nothing. Saving the same answer twice changes nothing.
 * It goes with the version tag of the person the step was drawn with ({@see RecordTags}).
 */
final readonly class SaveStatedAge
{
    /** The field of the answer: `adult` or `under18`. */
    public const string FIELD = 'statedAge';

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
     * Save the answer.
     *
     * @param  Request  $request  The form, with the answer.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $page = $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]);
        $age = StatedAge::tryFrom(FormInput::text($request, self::FIELD));
        if ($age === null) {
            return new RedirectResponse($page, 303);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', ShowOnboardingPerson::AGE_FORM, $page);
        }
        $changed = $this->api->changePerson($personId, new ChangePersonRequest(statedAge: $age), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePerson', ShowOnboardingPerson::AGE_FORM, $page);
        }

        return $this->outcome->done($request, $page, $age === StatedAge::Under18 ? 'Saved: under 18.' : 'Saved: 18 or older.');
    }
}
