<?php

declare(strict_types=1);

namespace App\Http\Requests\Memberships;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\People\ReadsDateOfBirth;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Memberships\Money;

/**
 * The input of accepting an invitation to take a place on a plan (docs/design.md MEM-2, D271, AGE-1, PAY-41):
 * the person's date of birth and, where they pay for a membership of their own that accepting ends, the refund
 * the invitation's read showed, so it is ended only as it was shown. Whether the person pays for one, and
 * whether that is still the refund, are the operation's to answer.
 */
#[Describes('The day the person was born: a day no later than today. Needed to accept, and refused where it is not in the age group they were invited in on the day they were invited, or is not the date on their record. Written to their record where it holds none.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('Where the person who signs in with the address pays for a membership of their own, which accepting ends: what is refunded of it to the payment method that paid its present term, as readMembershipInvitation gave it in ownMembership.refundAmount, an amount of nothing where nothing is. Required to accept where ownMembership was given, and refused where the person pays for none. Checked against what would be refunded now: an amount that is no longer that is refused as malformed.', field: 'refundAmount')]
#[Describes('A count of minor units, not below nothing.', field: 'refundAmount.amount')]
#[Describes('An ISO 4217 currency code: the organization\'s.', field: 'refundAmount.currency')]
#[Example(['dateOfBirth' => '1990-01-01'])]
final class AcceptMembershipInvitationRequest extends ApiRequest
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
            'dateOfBirth' => $this->dateOfBirthRules('sometimes'),
            'refundAmount' => ['sometimes', 'array', 'min:1'],
            'refundAmount.amount' => ['required_with:refundAmount', 'integer:strict', 'min:0', 'max:'.LedgerFields::MOST_MINOR_UNITS],
            'refundAmount.currency' => ['required_with:refundAmount', 'string', LedgerFields::CURRENCY_PATTERN],
        ];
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
