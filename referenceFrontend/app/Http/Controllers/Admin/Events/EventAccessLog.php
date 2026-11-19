<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\AccessRecordList;
use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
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
 * Who came in on a class's passes, for the Access log card of an event's admin page (docs/design.md
 * EVT-37, `listEventAccessRecords`): every scan of a pass of a registration for it, newest first,
 * {@see PAGE} a page, paged by the API's cursor in {@see CURSOR}. It is read only for an admin the API
 * says may see every registration; for any other the card is drawn disabled. Each row is what the
 * server gives this caller, and the server leaves out a scan whose person the caller may not see.
 *
 * The read asks a recent reauthentication. Where the server asks it, the card says so and offers Show
 * who came in, which opens the page again with {@see SHOW} in its address; only that request asks for
 * the dialog that confirms it is you ({@see Reauthentications::roundTrip()}), and once it is given the
 * page opens again with the log. So the event's page itself never waits behind the dialog.
 */
final readonly class EventAccessLog
{
    /** How many scans a page of the log holds. */
    public const int PAGE = 25;

    /** The query field that carries the log's cursor. */
    public const string CURSOR = 'accessLogCursor';

    /** The query field that asks for the dialog where the server asks a reauthentication first. */
    public const string SHOW = 'accessLog';

    /** The operation that answers the log. */
    public const string OPERATION = 'listEventAccessRecords';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $person  Whether the admin may see every registration.
     * @param  RefusalsForPeople  $refusals  A refused log as the card shows it.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $person,
        private RefusalsForPeople $refusals,
        private Reauthentications $reauthentications,
    ) {}

    /**
     * The log for the card, or the way to the dialog where the page asked for it.
     *
     * @param  string  $eventId  The event.
     * @param  Request  $request  The page's request, with the log's cursor and {@see SHOW}.
     * @return RedirectResponse|array{shown: bool, list: ?AccessRecordList, refused: ?ShownRefusal, confirmFirst: bool} `shown` is false
     *                                                                                                                  where the card is drawn disabled; `confirmFirst` where the server asks a reauthentication
     *                                                                                                                  before it gives the log.
     */
    public function of(string $eventId, Request $request): RedirectResponse|array
    {
        if (! $this->person->holds(PermissionKey::EventsRegistrationViewAll)) {
            return ['shown' => false, 'list' => null, 'refused' => null, 'confirmFirst' => false];
        }
        $list = $this->api->listEventAccessRecords($eventId, cursor: FormInput::query($request, self::CURSOR), limit: self::PAGE);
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
