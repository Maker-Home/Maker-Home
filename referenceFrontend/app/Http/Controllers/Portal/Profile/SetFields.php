<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\SetPersonProfileFieldsRequest;
use App\ApiClient\SetPersonProfileFieldsRequestValues;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/profile/fields`: set the person's values of the fields the organization defines
 * (docs/design.md MEM-13, `setPersonProfileFields`): every field the form held, each by its key, a field
 * left empty cleared. All are set or none. A refusal goes back to the form's own page in the API's words,
 * with what was typed; values saved go to the profile, which says so. They go with the version tag of the
 * record the form was drawn with ({@see RecordTags}).
 */
final readonly class SetFields
{
    /** The form's name on its page. */
    public const string FORM = 'profileFields';

    /** The group of the values, each under its field's key. */
    public const string VALUES_FIELD = 'values';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose values they are.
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
        $backTo = $this->urls->route('portal.profile.fields.edit');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setPersonProfileFields', self::FORM, $backTo);
        }
        $set = $this->api->setPersonProfileFields($token->personId, new SetPersonProfileFieldsRequest(self::values($request)), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setPersonProfileFields', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.profile'), 'Your details were saved.');
    }

    /**
     * The values the form sent, each by its field's key; an empty one clears its value.
     *
     * @param  Request  $request  The form.
     * @return list<SetPersonProfileFieldsRequestValues>
     */
    public static function values(Request $request): array
    {
        $values = [];
        foreach (FormInput::named($request, self::VALUES_FIELD) as $key => $value) {
            $value = trim($value);
            $values[] = new SetPersonProfileFieldsRequestValues($key, $value === '' ? null : $value);
        }

        return $values;
    }
}
