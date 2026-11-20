<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/profile/photo`: remove the person's photo (docs/design.md MEM-13, `removePersonPhoto`),
 * from the "are you sure" on the profile; with it goes its place on the page of a class the person
 * teaches. Back to the profile, which says so, or shows the API's refusal in the photo's card. It goes with
 * the version tag of the record the box was drawn with ({@see RecordTags}).
 */
final readonly class RemovePhoto
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose photo it is.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The profile.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $profile = $this->urls->route('portal.profile');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', SetPhoto::FORM, $profile);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'removePersonPhoto', SetPhoto::FORM, $profile);
        }
        $removed = $this->api->removePersonPhoto($token->personId, $etag);
        if ($removed instanceof Refusal) {
            return $this->outcome->refused($request, $removed, 'removePersonPhoto', SetPhoto::FORM, $profile);
        }

        return $this->outcome->done($request, $profile, 'Your photo was removed.');
    }
}
