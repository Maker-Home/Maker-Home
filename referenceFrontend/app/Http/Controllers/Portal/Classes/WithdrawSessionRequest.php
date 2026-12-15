<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/classes/requests/{sessionRequestId}`: Not interested, behind the kit's "are you sure", on the
 * page of classes or on a program's page (`withdrawSessionRequest`, docs/design.md EVT-17). It comes back to
 * where it was pressed, which says "Interest removed" once; a refusal is drawn there in the server's
 * words. The box on a program's page names the program in its field `programId`; with none, or one that is
 * not an id, the page of classes is where it was pressed. It goes with the request's version tag as the page
 * drew it ({@see RecordTags}).
 */
final readonly class WithdrawSessionRequest
{
    /** The form's name, on either page. */
    public const string FORM = 'withdrawSessionRequest';

    /** The field that names the program whose page the box is on. */
    public const string FROM_PROGRAM = 'programId';

    /** What an id looks like, as the routes take it. */
    private const string ID = '/^[A-Za-z0-9]{22,64}$/';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The page it was pressed on.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove the interest.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionRequestId  The request, from the path.
     */
    public function __invoke(Request $request, string $sessionRequestId): RedirectResponse
    {
        $programId = FormInput::text($request, self::FROM_PROGRAM);
        $back = preg_match(self::ID, $programId) === 1
            ? $this->urls->route('portal.classes.program', ['programId' => $programId])
            : $this->urls->route('portal.classes');
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'withdrawSessionRequest', self::FORM, $back);
        }
        $withdrawn = $this->api->withdrawSessionRequest($sessionRequestId, $etag);
        if ($withdrawn instanceof Refusal) {
            return $this->outcome->refused($request, $withdrawn, 'withdrawSessionRequest', self::FORM, $back);
        }

        return $this->outcome->done($request, $back, 'Interest removed');
    }
}
