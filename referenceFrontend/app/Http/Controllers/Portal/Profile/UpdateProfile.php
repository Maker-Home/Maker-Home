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
 * `PATCH /portal/profile`: change one's own contact details and emergency contact (docs/design.md POR-9,
 * `changePerson`), each part as the form holds it, a part left empty as none. A refusal goes back
 * to the form's own page ({@see ShowProfileForm}) in the API's words, with what was typed, each field at
 * fault marked, so a form sent from a modal is drawn again in it; a change saved goes to the profile,
 * which says so. The change goes with the version tag of the record the form was drawn with
 * ({@see RecordTags}).
 */
final readonly class UpdateProfile
{
    /** The form's name on the profile page. */
    public const string FORM = 'details';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose details they are.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The profile page and the form's own page.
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
        $backTo = $this->urls->route('portal.profile.edit');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $backTo);
        }
        $changed = $this->api->changePerson($token->personId, (new DetailsInput($request))->change(), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.profile'), 'Your details were saved.');
    }
}
