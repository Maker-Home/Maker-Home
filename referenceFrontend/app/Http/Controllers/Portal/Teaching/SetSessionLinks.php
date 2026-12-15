<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SessionRange;
use App\ApiClient\SetSessionLinksRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Sessions\SessionLinkRows;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/{sessionId}/links`: Save, on Links ({@see ShowSessionLinks}) (`setSessionLinks`,
 * docs/design.md EVT-11). It sends the class's links whole, in one call, with the class's version tag the
 * form was drawn with ({@see RecordTags}): every row with a title or an address, as typed, in the order of
 * their positions, rows of the same position in the order they were sent, and a row left empty not sent.
 * For a class of a run it sends the choice of sessions where it is not This session. A press of Add or Remove
 * with script off saves nothing and draws the form again with one row more or one row less. Saved, it lands
 * on the class's card, which says so once; refused, it goes back to the form in the server's words, the rows
 * put back in the order they were sent, so a fault the server names by a link's place is drawn at that row.
 * It touches nothing of the program's documents.
 */
final readonly class SetSessionLinks
{
    /** The name of the form Links. */
    public const string FORM = 'classLinks';

    /** The rows' field, as the operation names the list. */
    public const string FIELD = SessionLinkRows::FIELD;

    /** The field of the choice of sessions of a run. */
    public const string RANGE = 'range';

    /** What the card says once the links are saved. */
    public const string SAVED = 'Links saved';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and the class's card.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Save them.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $page = $this->urls->route('portal.teaching.links', ['sessionId' => $sessionId]);
        $sentBack = $this->outcome->rowsChanged($request, self::FORM, $page);
        if ($sentBack !== null) {
            return $sentBack;
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setSessionLinks', self::FORM, $page);
        }
        $rows = SessionLinkRows::ordered(FormInput::group($request, self::FIELD));
        $request->merge([self::FIELD => $rows]);
        $range = SessionRange::tryFrom(FormInput::text($request, self::RANGE));
        $set = $this->api->setSessionLinks(
            $sessionId,
            new SetSessionLinksRequest(
                SessionLinkRows::toLinks($rows),
                $range === null || $range === SessionRange::ThisSession ? Omitted::Field : $range,
            ),
            $etag,
        );
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setSessionLinks', self::FORM, $page);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]), self::SAVED);
    }
}
