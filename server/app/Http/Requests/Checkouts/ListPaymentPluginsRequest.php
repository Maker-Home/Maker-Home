<?php

declare(strict_types=1);

namespace App\Http\Requests\Checkouts;

use App\Enums\Payments\PaymentPluginUse;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use Illuminate\Validation\Rule;

/**
 * The input of listing the payment plugins offered for a checkout (docs/design.md PAY-4): which column of
 * the payment settings the checkout asks.
 */
#[Describes('What the checkout is for, the column of the payment settings it offers: the checkoutUse of the invoice or the purchase it pays; recurringCharges for a checkout that saves a payment method; adminCharges for a caller who pays or saves a method for someone else.', field: 'use')]
final class ListPaymentPluginsRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'use' => ['required', Rule::enum(PaymentPluginUse::class)],
        ];
    }

    /**
     * What the checkout is for.
     */
    public function use(): PaymentPluginUse
    {
        return PaymentPluginUse::from((string) $this->validated('use'));
    }
}
