<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the payments to instructors (docs/design.md INS-6): one instructor's, and those
 * paid from one day and until another, where asked, and the page.
 */
#[Describes('Only the payments to this instructor. An id that names nobody lists nothing.', field: 'personId')]
#[Describes('Only the payments made on this day or later, in the organization\'s time zone.', field: 'paidFrom')]
#[Describes('Only the payments made on this day or earlier, in the organization\'s time zone.', field: 'paidUntil')]
#[Filter('personId', reads: 'instructor')]
#[Filter('paidFrom', reads: 'paidOn')]
#[Filter('paidUntil', reads: 'paidOn')]
final class ListInstructorPaymentsRequest extends ApiRequest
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
            'personId' => ['sometimes', 'string', LedgerFields::ID_PATTERN],
            'paidFrom' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            'paidUntil' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            ...$this->pageRules(),
        ];
    }

    /**
     * The instructor asked for; null where none was sent.
     */
    public function personId(): ?string
    {
        $value = $this->validated('personId');

        return is_string($value) ? $value : null;
    }

    /**
     * The first day asked for, `Y-m-d`; null where none was sent.
     */
    public function paidFrom(): ?string
    {
        $value = $this->validated('paidFrom');

        return is_string($value) ? $value : null;
    }

    /**
     * The last day asked for, `Y-m-d`; null where none was sent.
     */
    public function paidUntil(): ?string
    {
        $value = $this->validated('paidUntil');

        return is_string($value) ? $value : null;
    }
}
