<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Integrations\PaymentFields;
use Illuminate\Validation\Validator;

/**
 * The input of giving the payment company's own id for the charge of a payment the import brought
 * (PAY-10, PAY-50): the id, as the company's dashboard shows it.
 */
#[Example(['providerReference' => 'ch_sample_8812'])]
#[Describes('The payment company\'s own id for the charge that took this payment, copied from the company\'s dashboard: 1 to 200 printable characters, with no space at either end.', field: 'providerReference', checkedBeyondRules: true)]
final class SetPaymentProviderReferenceRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'providerReference' => ['required', 'string', 'min:1', 'max:'.PaymentFields::REFERENCE_MAX_LENGTH],
        ];
    }

    /**
     * The check the rules cannot state: the id is one a payment company could give.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'providerReference' => function (Validator $validator): void {
                if ($validator->errors()->isEmpty() && ! PaymentFields::isProviderRecordId((string) $this->input('providerReference'))) {
                    $validator->errors()->add('providerReference', 'A charge ID has printable characters only, with no space at either end.');
                }
            },
        ];
    }

    /** The id given. */
    public function providerReference(): string
    {
        return (string) $this->validated('providerReference');
    }
}
