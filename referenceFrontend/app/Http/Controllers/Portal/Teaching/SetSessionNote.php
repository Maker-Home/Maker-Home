<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSessionRequest;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/teaching/{sessionId}/note`: Save, on Note ({@see ShowSessionNote}) (`changeSession` with the
 * note alone, docs/design.md EVT-11), with the session's version tag the form was drawn with
 * ({@see RecordTags}): the note as typed, an emptied one sent as none. Saved, it lands on the session's card,
 * which shows the note in its head and says so once; refused, it goes back to the form in the server's words.
 * A person known not to be allowed it is answered as the disabled control would be, before anything is sent.
 */
final readonly class SetSessionNote
{
    /** The name of the form Note. */
    public const string FORM = 'sessionNote';

    /** The field of the note, as the operation names it. */
    public const string FIELD = 'note';

    /** What the card says once the note is saved. */
    public const string SAVED = 'Note saved';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and the session's card.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed it.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private CurrentPerson $access,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $sessionId  The session.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $page = $this->urls->route('portal.teaching.note', ['sessionId' => $sessionId]);
        if ($this->access->knownNotPermitted('changeSession', [Relationship::Instructor])) {
            return $this->outcome->notPermitted($request, self::FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeSession', self::FORM, $page);
        }
        $note = trim(FormInput::text($request, self::FIELD));
        $changed = $this->api->changeSession($sessionId, new ChangeSessionRequest(note: $note === '' ? null : $note), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeSession', self::FORM, $page);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]), self::SAVED);
    }
}
