<?php

declare(strict_types=1);

namespace App\Http\Requests\PaymentReports;

use App\Support\Contract\QueryBoolean;

/**
 * The field that says which disputes the list of them keeps (docs/design.md ADM-1, PAY-11): whether only
 * those opened and not decided, optional, as the list and a dispute's place in it both read it.
 */
trait DisputeListFields
{
    /**
     * The rules of the filter.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'open' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * Whether to keep only the disputes opened and not decided.
     */
    public function openOnly(): bool
    {
        return $this->has('open') && $this->boolean('open');
    }
}
