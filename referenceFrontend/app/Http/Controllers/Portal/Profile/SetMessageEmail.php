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
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\EmailLines;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/profile/messageEmail`: send one's own messages to an address other than the one they sign
 * in with (docs/design.md POR-9, MEM-21, SEC-14, `changePerson` with `email` alone). The address is sent as
 * typed, and left empty as none, which sends the messages to the sign-in address again; nothing is checked
 * here that the API checks. The server sends the new address its confirming link, and the messages go there
 * once it is opened, so the profile says that, or, where the answer leaves no separate address, that the
 * messages go to the sign-in address. The change goes with the version tag of the record the form was drawn
 * with ({@see RecordTags}). A refusal goes back to the form's own page ({@see ShowMessageEmailForm}) in the
 * API's words, with what was typed.
 */
final readonly class SetMessageEmail
{
    /** The form's name on its page. */
    public const string FORM = 'messageEmail';

    /** The address's field, as the operation names it. */
    public const string FIELD = 'email';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose address it is.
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
        $backTo = $this->urls->route('portal.profile.messageEmail');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $backTo);
        }
        $typed = FormInput::text($request, self::FIELD);
        $changed = $this->api->changePerson($token->person->id, new ChangePersonRequest(email: $typed === '' ? null : $typed), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.profile'), self::said($changed));
    }

    /**
     * What the profile says once it is saved: that the link was sent and what opening it does, that the
     * messages go to the separate address already, or that they go to the sign-in address again.
     *
     * @param  Person  $changed  The record as the change answered it.
     */
    private static function said(Person $changed): string
    {
        $forMessages = EmailLines::forMessages($changed);
        if ($forMessages === null) {
            return RemoveMessageEmail::said($changed);
        }

        return EmailLines::waits($changed)
            ? 'We sent a link to '.$forMessages.'. Your messages go there once you open it.'
            : 'Your messages go to '.$forMessages.'.';
    }
}
