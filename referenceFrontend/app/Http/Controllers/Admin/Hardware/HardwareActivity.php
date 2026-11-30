<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\AccessRecordList;
use App\ApiClient\ApiPool;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareType;
use App\ApiClient\PendingCall;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\WebhookDeliveryList;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The reads of the card Recent activity on a piece of hardware's page (docs/design.md ADM-16, HW-7,
 * ACC-13), for a piece whose type's preset holds the access check: the last {@see LINES} deliveries to the
 * piece's own hook subscription (`listWebhookDeliveries` by that subscription's id), and the last
 * {@see LINES} entries of the access record from the piece (`listAccessRecords` by its id), both sent
 * together. A list is read only for a person who may call its operation, and the deliveries only where
 * the piece has a subscription. For any other type nothing is read and the card is not drawn.
 *
 * Both reads ask a recent reauthentication. Where the server asks it, the list says so and offers
 * Confirm it's you, which opens the page again with {@see CONFIRM} in its address; only that request asks
 * for the dialog that confirms it is you ({@see Reauthentications::roundTrip()}), so the page itself never
 * waits behind it.
 */
final readonly class HardwareActivity
{
    /** How many lines each list holds. */
    public const int LINES = 5;

    /** The query field that asks for the dialog where the server asks a reauthentication first. */
    public const string CONFIRM = 'confirmActivity';

    /** The operation that answers the deliveries. */
    public const string DELIVERIES = 'listWebhookDeliveries';

    /** The operation that answers the access record. */
    public const string ACCESS_RECORD = 'listAccessRecords';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  Whether the person may read each list.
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
     * Whether a piece's type asks the access check, as its preset in the client's catalogue says; false for
     * a type this frontend does not know.
     *
     * @param  Hardware  $piece  The piece.
     */
    public static function asksAccess(Hardware $piece): bool
    {
        return $piece->type instanceof HardwareType && in_array(PermissionKey::AccessAccessCheck->value, $piece->type->preset()['permissions'], true);
    }

    /**
     * The two lists of the card, or the way to the dialog where the page asked for it.
     *
     * @param  Hardware  $piece  The piece.
     * @param  Request  $request  The page's request, with {@see CONFIRM}.
     * @return RedirectResponse|array{hooks: array{shown: bool, list: ?WebhookDeliveryList, refused: ?ShownRefusal, confirmFirst: bool}, records: array{shown: bool, list: ?AccessRecordList, refused: ?ShownRefusal, confirmFirst: bool}}|null Null where the piece's type does not ask the access check. In each list, `shown` is false where the person may not read it, `list` is null with `shown` true where nothing was read for want of a subscription, and `confirmFirst` is true where the server asks a reauthentication first.
     */
    public function of(Hardware $piece, Request $request): RedirectResponse|array|null
    {
        if (! self::asksAccess($piece)) {
            return null;
        }
        $hooksShown = $this->person->mayCall(self::DELIVERIES);
        $recordsShown = $this->person->mayCall(self::ACCESS_RECORD);
        $subscription = $piece->webhookSubscription;
        $hooks = $hooksShown && $subscription !== null ? $this->pool->listWebhookDeliveries(webhookSubscriptionId: $subscription->id, limit: self::LINES) : null;
        $records = $recordsShown ? $this->pool->listAccessRecords(hardwareId: $piece->id, limit: self::LINES) : null;
        $lists = [
            'hooks' => $this->list($hooksShown, $hooks, self::DELIVERIES),
            'records' => $this->list($recordsShown, $records, self::ACCESS_RECORD),
        ];
        $waiting = array_keys(array_filter($lists, static fn (array $list): bool => $list['confirmFirst']));
        if ($waiting === [] || FormInput::query($request, self::CONFIRM) === null) {
            return $lists;
        }
        $asked = new ShownRefusal(RefusalCode::ReauthenticationNeeded->value, 'Confirm it is you to see the recent activity.');
        $shown = $this->reauthentications->roundTrip($asked, $waiting[0] === 'hooks' ? self::DELIVERIES : self::ACCESS_RECORD, [], $request);
        if ($shown instanceof RedirectResponse) {
            return $shown;
        }
        foreach ($waiting as $name) {
            $lists[$name] = ['shown' => true, 'list' => null, 'refused' => $shown, 'confirmFirst' => false];
        }

        return $lists;
    }

    /**
     * One list as the card draws it.
     *
     * @template T of WebhookDeliveryList|AccessRecordList
     *
     * @param  bool  $shown  Whether the person may read it.
     * @param  ?PendingCall<T>  $call  Its read; null where none was made.
     * @param  string  $operation  The operation that answers it, for the log of a refusal.
     * @return array{shown: bool, list: ?T, refused: ?ShownRefusal, confirmFirst: bool}
     */
    private function list(bool $shown, ?PendingCall $call, string $operation): array
    {
        $read = $call?->answer();
        if (! $read instanceof Refusal) {
            return ['shown' => $shown, 'list' => $read, 'refused' => null, 'confirmFirst' => false];
        }
        $refused = $this->refusals->forPerson($read, $operation);
        if ($refused->knownCode() === RefusalCode::ReauthenticationNeeded) {
            return ['shown' => true, 'list' => null, 'refused' => null, 'confirmFirst' => true];
        }

        return ['shown' => true, 'list' => null, 'refused' => $refused, 'confirmFirst' => false];
    }
}
