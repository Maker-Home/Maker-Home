<?php

declare(strict_types=1);

namespace App\Http\Requests\Payments;

use App\Http\Requests\Ledger\LedgerFields;

/**
 * The field that says which payments the list of them keeps (docs/design.md ADM-1, PAY-5): the payer,
 * optional, as the list and a payment's place in it both read it.
 */
trait PaymentListFields
{
    /**
     * The rules of the filter.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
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
