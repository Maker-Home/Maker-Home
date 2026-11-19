<?php

declare(strict_types=1);

namespace App\Http\Requests\Ledger;

use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Http\Requests\DayRangeFields;
use App\Services\Lists\DayRanges;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The fields that say which invoices a list of them keeps (docs/design.md ADM-1, PAY-5): the payer, the
 * type, where they stand, when they were raised, by two moments or by a preset of days, and whether
 * something on them is overdue, each optional, as the list and an invoice's place in it both read them.
 */
trait InvoiceListFields
{
    use DayRangeFields;

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'type' => ['sometimes', Rule::enum(LedgerInvoiceType::class)],
            'state' => ['sometimes', Rule::enum(LedgerInvoiceState::class)],
            'raisedFrom' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'raisedBefore' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            ...$this->presetRules(),
            'overdue' => ['sometimes', new QueryBoolean],
        ];
    }

    /**
     * The check the rules cannot state: a preset is not sent beside a moment.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return $this->presetCheck();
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
     * The type asked for; null for every type.
     */
    public function type(): ?LedgerInvoiceType
    {
        $type = $this->validated('type');

        return is_string($type) ? LedgerInvoiceType::from($type) : null;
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
     * Raised at or after this moment, as sent or as the preset resolves now; null for no bound.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function raisedFrom(DayRanges $ranges): ?\DateTimeImmutable
    {
        return $this->rangeMoments($ranges)[0];
    }

    /**
     * Raised before this moment, as sent or as the preset resolves now; null for no bound.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     */
    public function raisedBefore(DayRanges $ranges): ?\DateTimeImmutable
    {
        return $this->rangeMoments($ranges)[1];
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
}
