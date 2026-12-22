<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\AccessRecordList;
use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Who came in on a class's passes, for the Access log card of a session's admin page (docs/design.md
 * EVT-37, `listSessionAccessRecords`): every scan of a pass of a registration for it, newest first,
 * {@see PAGE} a page, paged by the API's cursor in {@see CURSOR}. It is read only for an admin who may
 * make that call; for any other the card is drawn disabled. Each row is what the
 * server gives this caller, and the server leaves out a scan whose person the caller may not see.
 *
 * The read asks a recent reauthentication. Where the server asks it, the card says so and offers Show
 * who came in, which opens the page again with {@see SHOW} in its address; only that request asks for
 * the dialog that confirms it is you ({@see Reauthentications::roundTrip()}), and once it is given the
 * page opens again with the log. So the session's page itself never waits behind the dialog.
 */
final readonly class SessionAccessLog
{
    /** How many scans a page of the log holds. */
    public const int PAGE = 25;

    /** The query field that carries the log's cursor. */
    public const string CURSOR = 'accessLogCursor';

    /** The query field that asks for the dialog where the server asks a reauthentication first. */
    public const string SHOW = 'accessLog';

    /** The operation that answers the log. */
    public const string OPERATION = 'listSessionAccessRecords';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  Whether the admin may read the log.
     * @param  RefusalsForPeople  $refusals  A refused log as the card shows it.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
    ) {}

    /**
     * The page of the log, added to the request's pool, as {@see of()} reads it; null where the admin may
     * not read it.
     *
     * @param  string  $sessionId  The session.
     * @param  Request  $request  The page's request, with the log's cursor.
     * @return ?PendingCall<AccessRecordList>
     */
    public function ask(string $sessionId, Request $request): ?PendingCall
    {
        return $this->person->mayCall(self::OPERATION) ? $this->pool->listSessionAccessRecords($sessionId, cursor: FormInput::query($request, self::CURSOR), limit: self::PAGE, returnTotalSize: true) : null;
    }

    /**
     * The log for the card, or the way to the dialog where the page asked for it.
     *
     * @param  string  $sessionId  The session.
     * @param  Request  $request  The page's request, with the log's cursor and {@see SHOW}.
     * @param  ?PendingCall<AccessRecordList>  $asked  The page, asked ({@see ask()}); null to read it here.
     * @return RedirectResponse|array{shown: bool, list: ?AccessRecordList, refused: ?ShownRefusal, confirmFirst: bool} `shown` is false
     *                                                                                                                  where the card is drawn disabled; `confirmFirst` where the server asks a reauthentication
     *                                                                                                                  before it gives the log.
     */
    public function of(string $sessionId, Request $request, PendingCall|AccessRecordList|null $asked = null): RedirectResponse|array
    {
        if (! $this->person->mayCall(self::OPERATION)) {
            return ['shown' => false, 'list' => null, 'refused' => null, 'confirmFirst' => false];
        }
        $list = $asked instanceof AccessRecordList ? $asked : ($asked !== null ? $asked->answer() : $this->pool->listSessionAccessRecords($sessionId, cursor: FormInput::query($request, self::CURSOR), limit: self::PAGE, returnTotalSize: true)->answer());
        if (! $list instanceof Refusal) {
            return ['shown' => true, 'list' => $list, 'refused' => null, 'confirmFirst' => false];
        }
        $refused = $this->refusals->forPerson($list, self::OPERATION);
        if ($refused->knownCode() !== RefusalCode::ReauthenticationNeeded) {
            return ['shown' => true, 'list' => null, 'refused' => $refused, 'confirmFirst' => false];
        }
        if (FormInput::query($request, self::SHOW) === null) {
            return ['shown' => true, 'list' => null, 'refused' => null, 'confirmFirst' => true];
        }
        $shown = $this->reauthentications->roundTrip($refused, self::OPERATION, [], $request);

        return $shown instanceof RedirectResponse ? $shown : ['shown' => true, 'list' => null, 'refused' => $shown, 'confirmFirst' => false];
    }
}
