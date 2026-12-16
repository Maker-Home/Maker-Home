<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Addresses\Addresses;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Ids;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/classes/requests/{sessionRequestId}`: Not interested, behind the kit's "are you sure", on a
 * program's page (`withdrawSessionRequest`, docs/design.md EVT-17). It comes back to the program's page, which
 * says "Interest removed" once; a refusal is drawn there in the server's words. The box names the program in
 * its field `programId`; with none, or one that is not an id, it comes back to the page of classes. It goes with the request's version tag as the page
 * drew it ({@see RecordTags}).
 */
final readonly class WithdrawSessionRequest
{
    /** The form's name. */
    public const string FORM = 'withdrawSessionRequest';

    /** The field that names the program whose page the box is on. */
    public const string FROM_PROGRAM = 'programId';

    /** What an id looks like, as the routes take it. */
    private const string ID = Ids::REGEX;

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The page it was pressed on.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Addresses $addresses,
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
            ? $this->addresses->programById($programId)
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
