<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/{personId}/private-photo/from-photo`: Use this photo, on the private photo's step
 * of a person's onboarding (docs/design.md MEM-22, MEM-13, readPersonPhoto, setPersonPrivatePhoto): reads
 * the photo the person gave and keeps it as their private photo, its bytes sent as they came; the
 * frontend keeps nothing of it. Saved or refused, the browser goes to the person's page, which redraws
 * the step, a refusal drawn in it in the server's words. It goes with the version tag of the person the
 * step was drawn with ({@see RecordTags}).
 */
final readonly class UseGivenPhoto
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The press, whose address says where the person's page was opened from.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $page = $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPersonPrivatePhoto', ShowOnboardingPerson::USE_PHOTO_FORM, $page);
        }
        $given = $this->api->readPersonPhoto($personId);
        if ($given instanceof Refusal) {
            return $this->outcome->refused($request, $given, 'readPersonPhoto', ShowOnboardingPerson::USE_PHOTO_FORM, $page);
        }
        $kept = $this->api->setPersonPrivatePhoto($personId, $given->bytes, $etag);
        if ($kept instanceof Refusal) {
            return $this->outcome->refused($request, $kept, 'setPersonPrivatePhoto', ShowOnboardingPerson::USE_PHOTO_FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Photo saved');
    }
}
