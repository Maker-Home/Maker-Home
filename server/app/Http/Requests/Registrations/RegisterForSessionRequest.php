<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\ExpectedTotalField;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;
use App\Support\Registrations\WalkInCodeSent;
use App\Support\Sessions\GuestRule;

/**
 * The input of registering for a session (docs/design.md EVT-3, AGE-6, PAY-17, PAY-18): the session, the
 * other people registered along with the person, and a discount code and a donation the person adds. Nothing is signed here: what the session asks is signed on its own (AGR-5).
 * Whether the session and each other person may be given is the operation's to answer, with `unknownReference`.
 */
#[Describes('The session to register for.', field: 'sessionId')]
#[Describes('The other people on record registered along with the person the path names, in the same call, each taking a seat on the same invoice at their own price: anyone the caller may register, the people of the caller\'s household and the children the caller is guardian of, at most 8, each once. A child whose age comes with a guardian is registered with a guardian on record in the same call. Left out for none.', field: 'attendeeIds')]
#[Example(['sessionId' => 'Kq7m8sHd', 'attendeeIds' => ['Bn3vXc8L']])]
#[Describes('How many guests the person brings, 0 to 8, where the session takes them: each takes a seat, and none is named. Left out for none.', field: 'guestCount')]
#[NamedInput(WalkInCodeFields::FIELD, WalkInCodeFields::SCHEMA)]
#[Describes(WalkInCodeFields::WORDS, field: WalkInCodeFields::FIELD)]
#[Describes('The code\'s id.', field: 'walkInCode.id')]
#[Describes('The code\'s secret.', field: 'walkInCode.secret')]
#[Describes(RegisterForSessionRequest::EXPECTED_TOTAL_WORDS, field: RegisterForSessionRequest::EXPECTED_TOTAL)]
#[NamedInput(ExpectedTotalField::FIELD, ExpectedTotalField::SCHEMA)]
#[Describes(ExpectedTotalField::AMOUNT_WORDS, field: ExpectedTotalField::FIELD.'.amount')]
#[Describes(ExpectedTotalField::CURRENCY_WORDS, field: ExpectedTotalField::FIELD.'.currency')]
#[Describes(RegisterForSessionRequest::CODE_WORDS, field: RegisterForSessionRequest::CODE)]
#[Describes(RegisterForSessionRequest::DONATION_WORDS, field: RegisterForSessionRequest::DONATION)]
#[Describes('The price paid once of the donation item the gift goes toward, as the item lists it: an item that anyone may give, offered at that price.', field: 'donation.itemPriceId')]
#[Describes('The amount given once, above nothing, in the currency the organization charges in: given where the price has no amount of its own, and only there, or the call is refused with invalidArgument.', field: 'donation.amount')]
#[Describes('A count of minor units above nothing.', field: 'donation.amount.amount')]
#[Describes('The pricing level of each person\'s seat, by its id: the person the path names first, then each person of attendeeIds in order (EVT-43). The person\'s guests take the person\'s. Needed where the session offers several levels, and left out where it offers one. A level that is not one the session offers is refused with unknownReference, one sold out with pricingLevelSoldOut, and more ids than people registered, or none for a person where the session offers several, with invalidArgument.', field: 'pricingLevelIds')]
#[Describes('An ISO 4217 currency code.', field: 'donation.amount.currency')]
#[PartOf('pricingLevelIds', 'sessionId')]
#[PartOf('donation.itemPriceId', 'sessionId')]
final class RegisterForSessionRequest extends ApiRequest
{
    /** The most other people registered along in one call. */
    public const int MOST_ATTENDEES = 8;

    /** The field of the amount the person was shown. */
    public const string EXPECTED_TOTAL = ExpectedTotalField::FIELD;

    /** What the contract says of it. */
    public const string EXPECTED_TOTAL_WORDS = 'The amount the caller was shown, tax included and their credit taken off: with a walk-in code, as the code\'s read gave it, amountDue, for the person alone, or as quotePrice gave it for everyone the call registers, which such a call always sends or is refused with invalidArgument; without one, as quotePrice gave it for everyone the call registers, the other people and the guests included, amountDue, which a call with anything to pay, by credit or the saved method, always sends or is refused with invalidArgument, nothing written. Where what this call would charge, less the payer\'s credit that comes off it, is not this amount to the minor unit, the call is refused with priceChanged, which carries total, what the call would charge; nothing is charged or written and a code stays open. A call that costs nothing is sent as an amount of 0.';

    /** The field of the discount code the person typed. */
    public const string CODE = 'code';

    /** What the contract says of it. */
    public const string CODE_WORDS = 'A discount code the person typed, in any case. It is applied to every seat and every materials fee of the call, by the rules of the code, and never to the donation. A code that cannot be used, or that takes nothing off any line of the call, is refused with codeRefused, whatever the reason, and nothing is charged. A code that does not exist, or that the person may not use today, is counted as a wrong guess against the caller\'s address. Its use is claimed when the charge is ordered, or when the call costs nothing with it. Left out for none.';

    /** The field of the donation added to the registration. */
    public const string DONATION = 'donation';

    /** What the contract says of it. */
    public const string DONATION_WORDS = 'A donation given once with the registration, toward a donation item: one more line on the same invoice, after the seats\' lines, charged with them and taken off by no code. Its receipt is sent when it is paid. Left out for none.';

    /** The most characters of a discount code, as a price quote takes it. */
    private const int CODE_MOST_CHARACTERS = 40;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'sessionId' => ['required', 'string', PlanFields::ID_PATTERN],
            'attendeeIds' => ['sometimes', 'list', 'max:'.self::MOST_ATTENDEES],
            'attendeeIds.*' => ['string', PlanFields::ID_PATTERN, 'distinct'],
            'guestCount' => ['sometimes', 'integer:strict', 'min:0', 'max:'.GuestRule::MOST],
            'pricingLevelIds' => ['sometimes', 'list', 'max:'.GuestRule::MOST_SEATS_A_CALL],
            'pricingLevelIds.*' => ['string', 'regex:'.InputIdNames::ID_PATTERN],
            ...WalkInCodeFields::rules(),
            ...ExpectedTotalField::rules(false),
            self::CODE => ['sometimes', 'string', 'min:1', 'max:'.self::CODE_MOST_CHARACTERS],
            self::DONATION => ['sometimes', 'array', 'min:1'],
            self::DONATION.'.itemPriceId' => ['required_with:'.self::DONATION, 'string', PlanFields::ID_PATTERN],
            self::DONATION.'.amount' => ['sometimes', 'array', 'min:1'],
            self::DONATION.'.amount.amount' => ['required_with:'.self::DONATION.'.amount', 'integer:strict', 'min:1', 'max:'.Money::LARGEST],
            self::DONATION.'.amount.currency' => ['required_with:'.self::DONATION.'.amount', 'string', LedgerFields::CURRENCY_PATTERN],
        ];
    }

    /**
     * The public id of the session.
     */
    public function sessionId(): string
    {
        return (string) $this->validated('sessionId');
    }

    /**
     * The public ids of the other people registered along, in the order sent.
     *
     * @return list<string>
     */
    public function attendeeIds(): array
    {
        $ids = $this->validated('attendeeIds');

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
     * The amount the caller was shown; null where none was sent.
     */
    public function expectedTotal(): ?Money
    {
        return ExpectedTotalField::of($this);
    }

    /**
     * The discount code as typed; null where none was sent.
     */
    public function discountCode(): ?string
    {
        $code = $this->validated(self::CODE);

        return is_string($code) ? $code : null;
    }

    /**
     * The donation item's price paid once the donation goes toward; null where no donation was sent.
     */
    public function donationPriceId(): ?string
    {
        $id = $this->validated(self::DONATION.'.itemPriceId');

        return is_string($id) ? $id : null;
    }

    /**
     * The amount of the donation, where its price has none; null where none was sent.
     */
    public function donationAmount(): ?Money
    {
        $amount = $this->validated(self::DONATION.'.amount');

        return is_array($amount) ? LedgerFields::money($amount) : null;
    }

    /**
     * The walk-in code sent, its id and its secret; null where none was.
     */
    public function walkInCode(): ?WalkInCodeSent
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return WalkInCodeFields::of($validated);
    }

    /**
     * The pricing level of each person's seat, in the order they are seated, as sent; none where none was sent.
     *
     * @return list<string>
     */
    public function pricingLevelIds(): array
    {
        $ids = $this->validated('pricingLevelIds');

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }
}
