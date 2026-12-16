<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\ExpectedTotalField;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;

/**
 * The input of changing the pricing level of a registration (docs/design.md EVT-44): the level it changes
 * to, by its id, and, to pay a dearer one with the payer's saved method at once, the amount the caller was
 * shown.
 */
#[Describes('The pricing level the registration changes to, by its id: one the session offers, not the one it holds, and not sold out. A level the session does not offer is refused with unknownReference.', field: 'pricingLevelId')]
#[NamedInput(ExpectedTotalField::FIELD, ExpectedTotalField::SCHEMA)]
#[Describes(ChangeRegistrationPricingLevelRequest::EXPECTED_TOTAL_WORDS, field: ExpectedTotalField::FIELD)]
#[Describes(ExpectedTotalField::AMOUNT_WORDS, field: ExpectedTotalField::FIELD.'.amount')]
#[Describes(ExpectedTotalField::CURRENCY_WORDS, field: ExpectedTotalField::FIELD.'.currency')]
#[Example(['pricingLevelId' => 'Kt3Lw8Nz'])]
#[PartOf('pricingLevelId', 'registrationId')]
final class ChangeRegistrationPricingLevelRequest extends ApiRequest
{
    /** What the contract says of the amount shown. */
    public const string EXPECTED_TOTAL_WORDS = 'Sent to pay a dearer level with the payer\'s saved method at once: the amount the caller was shown, tax included and the payer\'s credit taken off, as the option\'s amountDue in the registration\'s pricingLevelChanges gave it, with an amount of 0 where nothing would be charged. The difference is then invoiced to the payer and charged, and the answer carries the charge, which the client reads until it is settled; the registration takes the new level when it succeeds. Where what would be charged is not this amount to the minor unit, the call is refused with priceChanged, which carries total, and nothing is written or charged. A caller who is not the payer also holds the permission to charge any invoice and the matter\'s, and has given a recent reauthentication. Left out, a dearer level answers a purchase of the difference to pay instead.';

    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'pricingLevelId' => ['required', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            ...ExpectedTotalField::rules(false),
        ];
    }

    /**
     * The level it changes to.
     */
    public function pricingLevelId(): string
    {
        return (string) $this->validated('pricingLevelId');
    }

    /**
     * The amount the caller was shown to charge the saved method; null where it was not sent.
     */
    public function expectedTotal(): ?Money
    {
        return ExpectedTotalField::of($this);
    }
}
