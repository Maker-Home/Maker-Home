<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\RecordTags;
use App\Support\Portal\EmailLines;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/profile/messageEmail`: Remove on the line Email for messages of the profile's section Email, which sends
 * one's own messages to the address they sign in with again (docs/design.md POR-9, MEM-21, `changePerson`
 * with `email: null`). It goes with the version tag of the record the profile was drawn with
 * ({@see RecordTags}), and back to the profile, which says where the messages go now, or, refused, draws
 * the refusal in the section Email in the server's words.
 */
final readonly class RemoveMessageEmail
{
    /** The form's name on the profile. */
    public const string FORM = 'removeMessageEmail';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose address it is.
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
     * @param  Request  $request  The press.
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
        $changed = $this->api->changePerson($token->person->id, new ChangePersonRequest(email: null), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $profile);
        }

        return $this->outcome->done($request, $profile, self::said($changed));
    }

    /**
     * What the profile says once the messages go to the address the person signs in with again.
     *
     * @param  Person  $changed  The record as the change answered it.
     */
    public static function said(Person $changed): string
    {
        $email = EmailLines::email($changed);

        return $email === null ? 'Your details were saved.' : 'Your messages go to '.$email.' again.';
    }
}
