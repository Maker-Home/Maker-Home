<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Events\GuestRule;
use App\Support\Memberships\Money;
use App\Support\Registrations\WalkInCodeSent;

/**
 * The input of registering for an event (docs/design.md EVT-3, AGE-6): the event and the children
 * registered along with the person. Nothing is signed here: the waiver is signed on its own (AGR-5).
 * Whether the event and each child may be given is the operation's to answer, with `unknownReference`.
 */
#[Describes('The event to register for.', field: 'eventId')]
#[Describes('Children the caller is guardian of, registered along with the person in the same call, each taking a seat on the same invoice. A child whose age comes with a guardian is registered this way, with the guardian. Left out for none.', field: 'childIds')]
#[Example(['eventId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'childIds' => ['Bn3vXc8LmQ2wRt6YpK9sJf']])]
#[Describes('How many guests the person brings, 0 to 8, where the event takes them: each takes a seat, and none is named. Left out for none.', field: 'guestCount')]
#[NamedInput(WalkInCodeFields::FIELD, WalkInCodeFields::SCHEMA)]
#[Describes(WalkInCodeFields::WORDS, field: WalkInCodeFields::FIELD)]
#[Describes('The code\'s id.', field: 'walkInCode.id')]
#[Describes('The code\'s secret.', field: 'walkInCode.secret')]
#[Describes(RegisterForEventRequest::EXPECTED_TOTAL_WORDS, field: RegisterForEventRequest::EXPECTED_TOTAL)]
#[NamedInput(RegisterForEventRequest::EXPECTED_TOTAL, 'moneyInput')]
#[Describes('A count of minor units.', field: 'expectedTotal.amount')]
#[Describes('An ISO 4217 currency code.', field: 'expectedTotal.currency')]
final class RegisterForEventRequest extends ApiRequest
{
    /** The most children registered along in one call. */
    public const int MOST_CHILDREN = 8;

    /** The field of the amount the person was shown, sent with an event walk-in code. */
    public const string EXPECTED_TOTAL = 'expectedTotal';

    /** What the contract says of it. */
    public const string EXPECTED_TOTAL_WORDS = 'The amount the person was shown for the seat, tax included, as the code\'s read gave it: sent with an event walk-in code, and only with one, or the call is refused with malformed. Where what this call would charge the person registered is not this amount to the minor unit, the call is refused with priceChanged, which carries total, what the call would charge; nothing is charged and the code stays open. A seat that costs nothing is sent as an amount of 0.';

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'eventId' => ['required', 'string', PlanFields::ID_PATTERN],
            'childIds' => ['sometimes', 'list', 'max:'.self::MOST_CHILDREN],
            'childIds.*' => ['string', PlanFields::ID_PATTERN, 'distinct'],
            'guestCount' => ['sometimes', 'integer:strict', 'min:0', 'max:'.GuestRule::MOST],
            ...WalkInCodeFields::rules(),
            self::EXPECTED_TOTAL => ['sometimes', 'array', 'min:1'],
            self::EXPECTED_TOTAL.'.amount' => ['required_with:'.self::EXPECTED_TOTAL, 'integer:strict'],
            self::EXPECTED_TOTAL.'.currency' => ['required_with:'.self::EXPECTED_TOTAL, 'string', PlanFields::CURRENCY_PATTERN],
        ];
    }

    /**
     * The public id of the event.
     */
    public function eventId(): string
    {
        return (string) $this->validated('eventId');
    }

    /**
     * The public ids of the children, in the order sent.
     *
     * @return list<string>
     */
    public function childIds(): array
    {
        $ids = $this->validated('childIds');

        return is_array($ids) ? array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', $ids)) : [];
    }

    /**
     * How many guests the first person registered brings; 0 where none was sent.
     */
    public function guestCount(): int
    {
        $count = $this->validated('guestCount');

        return is_int($count) ? $count : 0;
    }

    /**
     * The amount the person was shown, sent with an event walk-in code; null where none was sent.
     */
    public function expectedTotal(): ?Money
    {
        $sent = $this->validated(self::EXPECTED_TOTAL);

        return is_array($sent) ? LedgerFields::money($sent) : null;
    }

    /**
     * The event walk-in code sent, its id and its secret; null where none was.
     */
    public function walkInCode(): ?WalkInCodeSent
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return WalkInCodeFields::of($validated);
    }
}
