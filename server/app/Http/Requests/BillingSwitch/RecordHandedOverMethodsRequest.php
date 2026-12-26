<?php

declare(strict_types=1);

namespace App\Http\Requests\BillingSwitch;

use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Http\Requests\ApiRequest;
use App\Services\Payments\PaymentMethods;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\ExternalTokenInput;

/**
 * The input of recording saved methods handed over between payment companies (PAY-48): the
 * pairs the two companies gave, each a saved method's old token and its new token at the receiving
 * payment company. Both tokens are credentials at their payment companies, so each is declared a token an outside
 * system gave: the contract marks it a secret, and it is never logged, kept or repeated back.
 */
#[Example(['pairs' => [['oldToken' => 'cus_old_8812', 'newToken' => 'cus_new_4471']]])]
#[ExternalTokenInput('pairs.*.oldToken')]
#[ExternalTokenInput('pairs.*.newToken')]
#[Describes('The pairs, as the two payment companies gave them.', field: 'pairs')]
#[Describes('The token the method had at the company that handed it over: the one the system holds now.', field: 'pairs.*.oldToken')]
#[Describes('The token the method has now at the payment company it was handed to.', field: 'pairs.*.newToken')]
final class RecordHandedOverMethodsRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        $token = ['required', 'string', 'max:'.SavedPaymentMethod::TOKEN_MAX_LENGTH];

        return [
            'pairs' => ['required', 'list', 'min:1', 'max:'.PaymentMethods::MOST_HANDED_OVER],
            'pairs.*' => ['required', 'array:oldToken,newToken'],
            'pairs.*.oldToken' => $token,
            'pairs.*.newToken' => $token,
        ];
    }

    /**
     * The pairs, by place.
     *
     * @return list<array{oldToken: string, newToken: string}>
     */
    public function pairs(): array
    {
        $pairs = [];
        foreach ((array) $this->validated('pairs') as $pair) {
            $pair = (array) $pair;
            $pairs[] = ['oldToken' => (string) ($pair['oldToken'] ?? ''), 'newToken' => (string) ($pair['newToken'] ?? '')];
        }

        return $pairs;
    }
}
