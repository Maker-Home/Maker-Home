<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Ledger\LedgerFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing the person payments (INS-6): one instructor's, and those
 * paid from one day and until another, where asked, and the page.
 */
#[Describes('Only the payments to this instructor. An id that names nobody lists nothing.', field: 'personId')]
#[Describes('Only the payments made on this day or later, in the organization\'s time zone.', field: 'from')]
#[Describes('Only the payments made on this day or earlier, in the organization\'s time zone.', field: 'until')]
#[Filter('personId', reads: 'person')]
#[Filter('from', reads: 'paidOn')]
#[Filter('until', reads: 'paidOn')]
final class ListAllPersonPaymentsRequest extends ApiRequest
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
            'from' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
            'until' => ['sometimes', 'string', LedgerFields::DAY_FORMAT],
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
    public function from(): ?string
    {
        $value = $this->validated('from');

        return is_string($value) ? $value : null;
    }

    /**
     * The last day asked for, `Y-m-d`; null where none was sent.
     */
    public function until(): ?string
    {
        $value = $this->validated('until');

        return is_string($value) ? $value : null;
    }
}
