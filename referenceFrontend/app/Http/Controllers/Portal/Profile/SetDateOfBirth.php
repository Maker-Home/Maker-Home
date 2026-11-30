<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonDateOfBirthRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/profile/dateOfBirth`: give one's own date of birth, once (docs/design.md PRM-10,
 * `changePersonDateOfBirth` on one's own record). The day is sent as typed, and left empty as none; nothing
 * is checked here that the API checks. The change goes with the version tag of the record the form was drawn
 * with ({@see RecordTags}). A refusal goes back to the form's own page ({@see ShowDateOfBirthForm}) in the
 * API's words, with what was typed and the field marked; saved, the profile says so.
 */
final readonly class SetDateOfBirth
{
    /** The form's name on its page. */
    public const string FORM = 'dateOfBirth';

    /** The day's field, as the operation names it. */
    public const string FIELD = 'dateOfBirth';

    /** What the profile says once it is saved. */
    public const string SAVED = 'Your date of birth is saved.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose date of birth it is.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The profile and the form's own page.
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
        $backTo = $this->urls->route('portal.profile.dateOfBirth');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePersonDateOfBirth', self::FORM, $backTo);
        }
        $typed = FormInput::text($request, self::FIELD);
        $given = $this->api->changePersonDateOfBirth($token->person->id, new ChangePersonDateOfBirthRequest(dateOfBirth: $typed === '' ? null : $typed), $etag);
        if ($given instanceof Refusal) {
            return $this->outcome->refused($request, $given, 'changePersonDateOfBirth', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.profile'), self::SAVED);
    }
}
