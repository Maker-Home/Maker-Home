<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Enums\Memberships\MembershipInvitationResponse;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\People\ReadsDateOfBirth;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\Money;
use Illuminate\Validation\Rule;

/**
 * The input of answering an invitation to take a place on a plan (docs/design.md MEM-2, D271, AGE-1, PAY-41):
 * accept or decline, and to accept, the person's date of birth and, where they pay for a membership of their
 * own that accepting ends, the refund the invitation's read showed, so it is ended only as it was shown.
 * Whether the person pays for one, and whether that is still the refund, are the operation's to answer.
 */
#[Describes('Accept the place, or decline it.', field: 'response')]
#[Describes('The day the person was born: a day no later than today. Needed to accept, and refused where it is not in the age group they were invited in on the day they were invited, or is not the date on their record. Written to their record where it holds none.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('Where the person who signs in with the address pays for a membership of their own, which accepting ends: what is refunded of it to the payment method that paid its present term, as readMembershipInvitation gave it in ownMembership.refundAmount, an amount of nothing where nothing is. Required to accept where ownMembership was given, and refused where the person pays for none and to decline. Checked against what would be refunded now: an amount that is no longer that is refused as malformed.', field: 'refundAmount')]
#[Describes('A count of minor units, not below nothing.', field: 'refundAmount.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s.', field: 'refundAmount.currency')]
#[Example(['response' => 'accepted', 'dateOfBirth' => '1990-01-01'])]
final class SetMembershipInvitationResponseRequest extends ApiRequest
{
    use ReadsDateOfBirth;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'response' => ['required', 'string', Rule::enum(MembershipInvitationResponse::class)],
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
            'refundAmount' => ['sometimes', 'array', 'min:1'],
            'refundAmount.amount' => ['required_with:refundAmount', 'integer:strict', 'min:0', 'max:'.LedgerFields::MOST_MINOR_UNITS],
            'refundAmount.currency' => ['required_with:refundAmount', 'string', LedgerFields::CURRENCY_PATTERN],
        ];
    }

    /**
     * The answer.
     */
    public function answer(): MembershipInvitationResponse
    {
        return MembershipInvitationResponse::from((string) $this->validated('response'));
    }

    /**
     * The refund the invitation's read showed; null where none was sent.
     */
    public function refundAmount(): ?Money
    {
        $amount = $this->validated('refundAmount');

        return is_array($amount) ? LedgerFields::money($amount) : null;
    }

    /**
     * The date of birth given, `Y-m-d`; null where none was.
     */
    public function dateOfBirth(): ?string
    {
        return $this->sentDateOfBirth()?->format('Y-m-d');
    }
}
