<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\WalkInCodeStatus;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /walkIn?code=…&secret=…`: where the session walk-in code on an instructor's card lands, scanned with
 * the person's own phone (docs/design.md EVT-40, SEC-18, SEC-19). It reads the code with its secret. An
 * open code is kept for its session in this browser's session ({@see WalkInCodes}) until it runs out, and the browser goes on
 * to the session's own page, whose address carries nothing of the code; any other code, or one that is
 * wrong, leads to the page that says it no longer works. This address is never kept and sends no
 * referrer (App\Support\SecretFields).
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
     * @param  UrlGenerator  $urls  The pages it leads to.
     */
    public function __construct(
        private ApiClient $api,
        private WalkInCodes $codes,
        private UrlGenerator $urls,
    ) {}

    /**
     * Read the code, and go on to its session's page.
     *
     * @param  Request  $request  The request, whose query holds the code and its secret.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $query = $request->query->all();
        $codeId = $query[self::CODE_FIELD] ?? null;
        $secret = $query[self::SECRET_FIELD] ?? null;
        $notWorking = new RedirectResponse($this->urls->route('walkIn.notWorking', [], false), 303);
        if (! is_string($codeId) || preg_match('/^[A-Za-z0-9]{22,64}$/', $codeId) !== 1 || ! is_string($secret) || $secret === '' || strlen($secret) > self::LONGEST_SECRET) {
            return $notWorking;
        }
        $code = $this->api->readWalkInCode($codeId, $secret);
        if ($code instanceof Refusal || $code->status !== WalkInCodeStatus::Open) {
            return $notWorking;
        }
        $this->codes->keep($code->sessionId, $code->id, $secret, $code->expiresAt);

        return new RedirectResponse($this->urls->route('sessions.show', ['sessionId' => $code->sessionId], false), 303);
    }
}
