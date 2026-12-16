<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\WalkInCodeStatus;
use App\Support\Addresses\Addresses;
use App\Support\Ids;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /walk-in?code=…&secret=…`: where the session walk-in code on an instructor's card lands, scanned with
 * the person's own phone (docs/design.md EVT-40, SEC-18, SEC-19). It reads the code with its secret. An open
 * code is kept for its session in this browser's session ({@see WalkInCodes}) until it runs out, and the
 * browser goes on to the session's own page, whose address carries nothing of the code; any other code, or one
 * that is wrong, is answered at this address with the page that says it no longer works. This address is never
 * kept and sends no referrer (App\Support\SecretFields).
 */
final readonly class OpenWalkInCode
{
    /** The query's field that carries the code's id. */
    public const string CODE_FIELD = 'code';

    /** The query's field that carries the code's secret. */
    public const string SECRET_FIELD = 'secret';

    /** The longest secret passed on. */
    private const int LONGEST_SECRET = 200;

    /**
     * @param  ApiClient  $api  The API, with the signed-in person's token where there is one.
     * @param  WalkInCodes  $codes  Where the code is kept.
     * @param  ShowWalkInNotWorking  $notWorking  The page that says it no longer works, drawn at this address.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     */
    public function __construct(
        private ApiClient $api,
        private WalkInCodes $codes,
        private ShowWalkInNotWorking $notWorking,
        private Addresses $addresses,
    ) {}

    /**
     * Read the code, and go on to its session's page.
     *
     * @param  Request  $request  The request, whose query holds the code and its secret.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $query = $request->query->all();
        $codeId = $query[self::CODE_FIELD] ?? null;
        $secret = $query[self::SECRET_FIELD] ?? null;
        if (! is_string($codeId) || preg_match(Ids::REGEX, $codeId) !== 1 || ! is_string($secret) || $secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return ($this->notWorking)();
        }
        $code = $this->api->readWalkInCode($codeId, $secret);
        if ($code instanceof Refusal || $code->status !== WalkInCodeStatus::Open) {
            return ($this->notWorking)();
        }
        $this->codes->keep($code->sessionId, $code->id, $secret, $code->expiresAt);

        return new RedirectResponse($this->addresses->sessionById($code->sessionId, false), 303);
    }
}
