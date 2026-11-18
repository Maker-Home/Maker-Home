<?php

declare(strict_types=1);

namespace App\Http\Requests\PaymentReports;

use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing the orders to give money back (docs/design.md PAY-10, PAY-16): only orders that
 * stand in some states, only those stuck or only those not, each if wanted, and the page.
 */
#[Describes('Only orders that stand in one of these states now, by their values with a comma between, as `awaitingConfirmation,lapsed`. Left out for every state.', field: 'state')]
#[Describes('Only refunds stuck at their payment company, sent or pending past the setting\'s age since they were first sent, with `true`; only those not stuck with `false`. Left out for both.', field: 'stuck')]
#[Filter('state')]
#[Filter('stuck')]
final class ListRefundOrdersRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        $state = '(?:'.implode('|', array_map(static fn (PaymentReportsRefundState $state): string => $state->value, PaymentReportsRefundState::cases())).')';

        return [
            'state' => ['sometimes', 'string', 'max:256', 'regex:/^'.$state.'(?:,'.$state.')*$/'],
            'stuck' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * The states asked for, each once, in the order of the states; none for every state.
     *
     * @return list<PaymentReportsRefundState>
     */
    public function states(): array
    {
        $states = $this->validated('state');
        if (! is_string($states)) {
            return [];
        }
        $named = explode(',', $states);

        return array_values(array_filter(PaymentReportsRefundState::cases(), static fn (PaymentReportsRefundState $state): bool => in_array($state->value, $named, true)));
    }

    /**
     * Whether only refunds stuck, or only those not; null for both.
     */
    public function stuck(): ?bool
    {
        return $this->has('stuck') ? $this->boolean('stuck') : null;
    }
}
