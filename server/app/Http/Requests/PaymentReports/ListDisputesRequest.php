<?php

declare(strict_types=1);

namespace App\Http\Requests\PaymentReports;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;

/**
 * The input of listing disputes (docs/design.md PAY-11): whether only those not decided, and the page.
 */
#[Describes('Whether to list only the disputes opened and not decided. Left out, every dispute is listed.', field: 'open')]
#[Filter('open', reads: 'state')]
final class ListDisputesRequest extends ApiRequest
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
            'open' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * Whether to list only the disputes opened and not decided.
     */
    public function openOnly(): bool
    {
        return $this->has('open') && $this->boolean('open');
    }
}
