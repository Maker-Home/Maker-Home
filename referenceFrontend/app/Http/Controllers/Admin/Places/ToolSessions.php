<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\ToolSessionList;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Who used a tool, for the Sessions card of the tool's page (docs/design.md ACC-9, ACC-13,
 * `listToolSessions`): its sessions, newest first, {@see PAGE} a page, paged by the API's cursor in
 * {@see CURSOR}. They are read only for a person who holds the permission to read the access record;
 * for any other the card says they cannot see who used the tool, and nothing is read. A steward limited
 * to an area holds that permission too, and the server alone keeps them to their area's tools. Each row
 * is what the server gives this caller.
 *
 * The read asks a recent reauthentication. Where the server asks it, the card says so and offers Confirm
 * it's you, which opens the page again with {@see SHOW} in its address; only that request asks for the
 * dialog that confirms it is you ({@see Reauthentications::roundTrip()}), and once it is given the page
 * opens again with the sessions. So the tool's page itself never waits behind the dialog.
 */
final readonly class ToolSessions
{
    /** How many sessions a page of the card holds. */
    public const int PAGE = 20;

    /** The query field that carries the card's cursor. */
    public const string CURSOR = 'sessionsCursor';

    /** The query field that asks for the dialog where the server asks a reauthentication first. */
    public const string SHOW = 'sessions';

    /** The card's part, which Older redraws. */
    public const string PART = 'placeSessions';

    /** The operation that answers the card. */
    public const string OPERATION = 'listToolSessions';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  Whether the person may read the access record.
     * @param  RefusalsForPeople  $refusals  A refused read as the card shows it.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
    ) {}

    /**
     * The page of the sessions, added to the request's pool, as {@see of()} reads it; null where the person
     * may not see who used the tool.
     *
     * @param  string  $toolId  The tool.
     * @param  Request  $request  The page's request, with the card's cursor.
     * @return ?PendingCall<ToolSessionList>
     */
    public function ask(string $toolId, Request $request): ?PendingCall
    {
        return $this->person->mayCall('listToolSessions') ? $this->pool->listToolSessions(toolId: $toolId, cursor: FormInput::query($request, self::CURSOR), limit: self::PAGE, returnTotalSize: true) : null;
    }

    /**
     * The sessions for the card, or the way to the dialog where the page asked for it.
     *
     * @param  string  $toolId  The tool.
     * @param  Request  $request  The page's request, with the card's cursor and {@see SHOW}.
     * @param  ?PendingCall<ToolSessionList>  $asked  The page, asked ({@see ask()}); null to read it here.
     * @return RedirectResponse|array{shown: bool, list: ?ToolSessionList, refused: ?ShownRefusal, confirmFirst: bool} `shown` is false
     *                                                                                                                 where the person may not see who used the tool; `confirmFirst` where the server asks a
     *                                                                                                                 reauthentication before it gives the sessions.
     */
    public function of(string $toolId, Request $request, ?PendingCall $asked = null): RedirectResponse|array
    {
        if (! $this->person->mayCall('listToolSessions')) {
            return ['shown' => false, 'list' => null, 'refused' => null, 'confirmFirst' => false];
        }
        $list = ($asked ?? $this->pool->listToolSessions(toolId: $toolId, cursor: FormInput::query($request, self::CURSOR), limit: self::PAGE, returnTotalSize: true))->answer();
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
