<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing payments (docs/design.md ADM-1, PAY-5): the payer, optional, and the page.
 */
#[Describes('Only payments this person made.', field: 'personId')]
#[Filter('personId', reads: 'payer')]
final class ListPaymentsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filter, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The payer asked for, by public id; null for every payer.
     */
    public function personId(): ?string
    {
        $id = $this->validated('personId');

        return is_string($id) ? $id : null;
    }
}
