<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonRequest;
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
 * `PUT /portal/profile/gravatar`: whether the person's Gravatar is their picture where they gave no photo
 * (docs/design.md MEM-13, `changePerson`'s `useGravatar`), from the box Use my Gravatar in the photo's
 * card. Back to the profile, which says what was done, or shows the API's refusal in the photo's card,
 * with the box drawn as the record still has it. It goes with the version tag of the record the card was
 * drawn with ({@see RecordTags}).
 */
final readonly class SetGravatar
{
    /** The form's name on its page. */
    public const string FORM = 'profileGravatar';

    /** The box: `1` where it is ticked; a box left clear sends nothing. */
    public const string USE_FIELD = 'useGravatar';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose choice it is.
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
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $profile);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $profile);
        }
        $use = FormInput::ticked($request, self::USE_FIELD);
        $changed = $this->api->changePerson($token->personId, new ChangePersonRequest(useGravatar: $use), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $profile);
        }

        return $this->outcome->done($request, $profile, $use ? 'Your Gravatar is used where you have no photo here.' : 'Your Gravatar is no longer used.');
    }
}
