<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionPurchases;

use App\Enums\Purchases\PurchaseState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the purchases of seats at a session (docs/design.md EVT-6, SEC-13): those in one
 * state, the open ones where none is sent, a page at a time.
 */
#[Describes('Only purchases in this state; the open ones, which hold seats now, where left out.', field: 'state')]
#[Filter('state')]
final class ListSessionPurchasesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The fields.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'state' => ['sometimes', Rule::enum(PurchaseState::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The state asked for: open where none was sent.
     */
    public function state(): PurchaseState
    {
        $state = $this->validated('state');

        return is_string($state) ? PurchaseState::from($state) : PurchaseState::Open;
    }
}
