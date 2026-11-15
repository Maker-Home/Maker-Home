<?php

declare(strict_types=1);

namespace App\Http\Requests\Ledger;

use App\Enums\Ledger\LedgerInvoiceKind;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Support\Contract\QueryBoolean;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/**
 * The fields that say which invoices a list of them keeps (docs/design.md ADM-1, PAY-5): the payer, the
 * kind, where they stand, when they were raised and whether something on them is overdue, each optional,
 * as the list and an invoice's place in it both read them.
 */
trait InvoiceListFields
{
    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'kind' => ['sometimes', Rule::enum(LedgerInvoiceKind::class)],
            'state' => ['sometimes', Rule::enum(LedgerInvoiceState::class)],
            'raisedFrom' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'raisedBefore' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'overdue' => ['sometimes', new QueryBoolean],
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

    /**
     * The kind asked for; null for every kind.
     */
    public function kind(): ?LedgerInvoiceKind
    {
        $kind = $this->validated('kind');

        return is_string($kind) ? LedgerInvoiceKind::from($kind) : null;
    }

    /**
     * Where they stand; null for anywhere.
     */
    public function state(): ?LedgerInvoiceState
    {
        $state = $this->validated('state');

        return is_string($state) ? LedgerInvoiceState::from($state) : null;
    }

    /**
     * Raised at or after this moment; null for no bound.
     */
    public function raisedFrom(): ?\DateTimeImmutable
    {
        return $this->moment('raisedFrom');
    }

    /**
     * Raised before this moment; null for no bound.
     */
    public function raisedBefore(): ?\DateTimeImmutable
    {
        return $this->moment('raisedBefore');
    }

    /**
     * Only overdue ones, only ones not overdue, or null for both.
     */
    public function overdue(): ?bool
    {
        $value = $this->validated('overdue');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }

    /**
     * A moment of the query; null when not sent.
     *
     * @param  string  $field  The field.
     */
    private function moment(string $field): ?\DateTimeImmutable
    {
        $value = $this->validated($field);

        return is_string($value) ? CarbonImmutable::parse($value)->utc()->toDateTimeImmutable() : null;
    }
}
