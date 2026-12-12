<?php

declare(strict_types=1);

namespace App\Http\Requests\LegacySubscriptions;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Integrations\PaymentFields;
use App\Support\LegacySubscriptions\NewLegacySubscription;
use App\Support\Memberships\Money;
use Illuminate\Validation\Validator;

/**
 * The input of making a legacy subscription by hand (docs/design.md PAY-53): the plugin whose payment
 * company runs it and the membership it pays for, each required, and what is known of it at the company,
 * each of which may be left out.
 */
#[NamedInput('amount', 'moneyInput')]
#[Describes('The payment plugin whose payment company runs it, one in use that reports the subscriptions it runs itself.', field: 'pluginId')]
#[Describes('The membership it pays for, one in force.', field: 'membershipId')]
#[Describes('The payment company\'s own id for the subscription, unique for the plugin. Left out where it is not known yet: the first notice of it that matches its payer by email gives it. It never reads as a card\'s number.', field: 'providerReference', checkedBeyondRules: true)]
#[Describes('The payer\'s email address at the payment company, which a notice of it is matched by. Left out where it is not known.', field: 'payerEmail')]
#[Describes('What it takes for each payment, not below nothing. Left out where it is not known: the payments reported give it.', field: 'amount', checkedBeyondRules: true)]
#[Describes('A count of minor units.', field: 'amount.amount')]
#[Describes('An ISO 4217 currency code.', field: 'amount.currency')]
#[Describes('The months each payment is for. Left out where it is not known: the payments reported, or else the plan\'s term, give it.', field: 'intervalMonths')]
#[Example(['pluginId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'membershipId' => 'Mb7mZx2NvR9tLb4WpY8sHd', 'providerReference' => 'I-EXAMPLE123', 'payerEmail' => 'payer@example.org', 'amount' => ['amount' => 2500, 'currency' => 'USD'], 'intervalMonths' => 1])]
final class CreateLegacySubscriptionRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'pluginId' => ['required', 'string', LedgerFields::ID_PATTERN],
            'membershipId' => ['required', 'string', LedgerFields::ID_PATTERN],
            'providerReference' => ['sometimes', 'string', 'min:1', 'max:'.LegacySubscriptionFields::MOST_REFERENCE, LegacySubscriptionFields::REFERENCE_PATTERN],
            'payerEmail' => ['sometimes', 'string', 'max:254', 'email:strict'],
            'amount' => ['sometimes', 'array', 'min:1'],
            'amount.amount' => ['required_with:amount', 'integer:strict', 'max:'.Money::LARGEST],
            'amount.currency' => ['required_with:amount', 'string', PlanFields::CURRENCY_PATTERN],
            'intervalMonths' => ['sometimes', 'integer:strict', 'min:1', 'max:120'],
        ];
    }

    /**
     * The checks the rules cannot state: the amount is not below nothing, and the company's id is one and
     * does not read as a card's number.
     *
     * @return array<string, \Closure(Validator): void> Each check, by the field it can fail.
     */
    public function after(): array
    {
        return [
            'amount' => function (Validator $validator): void {
                $amount = $this->input('amount.amount');
                if ($validator->errors()->isEmpty() && is_int($amount) && $amount < 0) {
                    $validator->errors()->add('amount', 'The amount is not below nothing.');
                }
            },
            'providerReference' => function (Validator $validator): void {
                $reference = $this->input('providerReference');
                if ($validator->errors()->isEmpty() && is_string($reference) && ! PaymentFields::isProviderReference($reference)) {
                    $validator->errors()->add('providerReference', 'This is not an id the payment company gives a subscription.');
                }
            },
        ];
    }

    /**
     * What it is made with.
     */
    public function subscription(): NewLegacySubscription
    {
        $reference = $this->validated('providerReference');
        $email = $this->validated('payerEmail');
        $months = $this->validated('intervalMonths');

        return new NewLegacySubscription(
            (string) $this->validated('pluginId'),
            (string) $this->validated('membershipId'),
            is_string($reference) ? $reference : null,
            is_string($email) ? $email : null,
            $this->has('amount') ? new Money((int) $this->validated('amount.amount'), (string) $this->validated('amount.currency')) : null,
            is_int($months) ? $months : null,
        );
    }
}
