<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing what one instructor earned (docs/design.md INS-4, INS-5, INS-6): one status's
 * lines, where asked, and the page.
 */
#[Describes('Only the lines waiting for approval, only those approved and not paid yet, or only those paid.', field: 'status')]
#[Filter('status')]
final class ListPersonInstructorEarningsRequest extends ApiRequest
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
            'status' => ['sometimes', Rule::enum(InstructorEarningStatus::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The status asked for; null where none was sent.
     */
    public function status(): ?InstructorEarningStatus
    {
        $value = $this->validated('status');

        return is_string($value) ? InstructorEarningStatus::from($value) : null;
    }
}
