<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\CompletePurchaseRequest;
use App\ApiClient\EmergencyContactInput;
use App\ApiClient\Omitted;
use App\ApiClient\Purchase;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\StartEventPurchaseRequest;
use App\ApiClient\StartEventPurchaseRequestChildren;
use App\Contracts\RandomSource;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /events/{eventId}/purchases`: a visitor presses the button on the nonmember's side of an event's
 * panel (docs/design.md EVT-4, EVT-6, D214, `startEventPurchase`), which holds their seats. It sends
 * exactly what the form asked, as typed: the name and the email address; the date of birth where it was
 * typed; who is coming, the buyer, the buyer and their children, or the children alone; each child's name
 * and date of birth; and the emergency contact where it was typed. The server checks every rule and
 * prices the seats; nothing of a person is made until the purchase is completed.
 *
 * The purchase and its secret are kept in this browser's session for the event ({@see HeldPurchases}),
 * and the browser goes back to the event's page, which draws the held step. Where it asks no agreement and
 * there is nothing to pay, it is completed at once (`completePurchase`), and the page says they are
 * registered. A refusal goes back to the page in the server's words, with what was typed put back.
 *
 * "Add another child" sends the same form with one more row asked: nothing is sent to the server, and the
 * form is drawn again with what was typed and the row.
 */
final readonly class StartEventPurchase
{
    /** The field of the form that says who is coming. */
    public const string WHO_FIELD = 'who';

    /** The buyer comes alone. */
    public const string ME = 'me';

    /** The buyer comes with their children. */
    public const string ME_AND_CHILDREN = 'meAndChildren';

    /** Only the buyer's children come. */
    public const string CHILDREN = 'children';

    /** The field of the form that says how many rows for children it drew. */
    public const string ROWS_FIELD = 'childRows';

    /** The button that asks one more row for a child. */
    public const string MORE_FIELD = 'addChild';

    /** What the side says where children are coming and none is named. */
    public const string NO_CHILD = 'Give the name and date of birth of each child coming.';

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor.
     * @param  HeldPurchases  $held  Where the purchase is kept.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  RandomSource  $random  A key for completing at once.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private FormOutcome $outcome,
        private RandomSource $random,
        private UrlGenerator $urls,
    ) {}

    /**
     * Hold the seats.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        if (FormInput::sent($request, self::MORE_FIELD) !== null) {
            $rows = max(1, (int) FormInput::text($request, self::ROWS_FIELD));
            $request->merge([self::ROWS_FIELD => (string) min(NonmemberSide::MOST_CHILDREN, $rows + 1)]);
            $request->flashExcept(['_token', IdempotencyKeys::FIELD]);

            return new RedirectResponse($backTo, 303);
        }
        $who = FormInput::text($request, self::WHO_FIELD);
        $children = in_array($who, [self::ME_AND_CHILDREN, self::CHILDREN], true) ? self::children($request) : [];
        if ($children === [] && in_array($who, [self::ME_AND_CHILDREN, self::CHILDREN], true)) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NO_CHILD, 'No child was named.', ['children.0.name' => self::NO_CHILD], null, null)), 'startEventPurchase', NonmemberSide::START_FORM, $backTo);
        }
        $email = trim(FormInput::text($request, 'email'));
        $started = $this->api->startEventPurchase($eventId, new StartEventPurchaseRequest(
            name: FormInput::text($request, 'name'),
            email: $email,
            dateOfBirth: FormInput::filled($request, 'dateOfBirth') ?? Omitted::Field,
            emergencyContact: self::emergencyContact($request),
            attends: $who === self::CHILDREN ? false : Omitted::Field,
            children: $children === [] ? Omitted::Field : $children,
            guestCount: $who === self::CHILDREN ? Omitted::Field : Guests::chosen($request),
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'startEventPurchase', NonmemberSide::START_FORM, $backTo);
        }
        $purchase = $started->purchase;
        $this->held->keep($eventId, $purchase->id, $started->secret, count($children), $email);
        if (! self::finishesAtOnce($purchase)) {
            return new RedirectResponse($backTo, 303);
        }
        $completed = $this->api->completePurchase($purchase->id, new CompletePurchaseRequest($started->secret), bin2hex($this->random->bytes(16)));
        if ($completed instanceof Refusal) {
            return $this->outcome->refused($request, $completed, 'completePurchase', NonmemberSide::HELD_FORM, $backTo);
        }

        return new RedirectResponse($backTo, 303);
    }

    /**
     * Whether a purchase just started is completed at once: it asks no agreement and has nothing to pay.
     *
     * @param  Purchase  $purchase  The purchase.
     */
    private static function finishesAtOnce(Purchase $purchase): bool
    {
        return $purchase->agreements === [] && $purchase->price->total->amount === 0;
    }

    /**
     * Each child as typed, in the order of the rows; a row left empty is left out.
     *
     * @param  Request  $request  The form.
     * @return list<StartEventPurchaseRequestChildren>
     */
    private static function children(Request $request): array
    {
        $children = [];
        foreach (FormInput::group($request, 'children') as $row) {
            $name = is_array($row) && is_string($row['name'] ?? null) ? $row['name'] : '';
            $day = is_array($row) && is_string($row['dateOfBirth'] ?? null) ? $row['dateOfBirth'] : '';
            if (trim($name) !== '' || $day !== '') {
                $children[] = new StartEventPurchaseRequestChildren($name, $day);
            }
        }

        return array_slice($children, 0, NonmemberSide::MOST_CHILDREN);
    }

    /**
     * The emergency contact as typed; left out where nothing of it was.
     *
     * @param  Request  $request  The form.
     */
    private static function emergencyContact(Request $request): EmergencyContactInput|Omitted
    {
        $contact = FormInput::group($request, 'emergencyContact');
        $name = is_string($contact['name'] ?? null) ? $contact['name'] : '';
        $phone = is_string($contact['phone'] ?? null) ? $contact['phone'] : '';
        $relationship = is_string($contact['relationship'] ?? null) ? trim($contact['relationship']) : '';
        if (trim($name) === '' && trim($phone) === '') {
            return Omitted::Field;
        }

        return new EmergencyContactInput($name, $phone, $relationship === '' ? Omitted::Field : $relationship);
    }
}
