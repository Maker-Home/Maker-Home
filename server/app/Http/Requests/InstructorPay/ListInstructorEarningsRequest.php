<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorPay;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The input of listing what instructors earned (docs/design.md INS-4, INS-5, INS-7): one instructor's,
 * one class's, one status's, and the lines questioned or the others, where asked, and the page.
 */
#[Describes('Only the lines of this instructor. An id that names nobody lists nothing.', field: 'personId')]
#[Describes('Only the lines of this class. An id that names no class lists nothing.', field: 'eventId')]
#[Describes('Only the lines waiting for approval, only those approved and not paid yet, or only those paid.', field: 'status')]
#[Describes('With true, only the lines whose instructor\'s question waits for an answer, the latest question first; with false, only the others.', field: 'questioned')]
#[Filter('personId', reads: 'instructor')]
#[Filter('eventId', reads: 'event')]
#[Filter('status')]
#[Filter('questioned', reads: 'question')]
final class ListInstructorEarningsRequest extends ApiRequest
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
            'personId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'eventId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            'status' => ['sometimes', Rule::enum(InstructorEarningStatus::class)],
            'questioned' => ['sometimes', new QueryBoolean],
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
     * The class asked for; null where none was sent.
     */
    public function eventId(): ?string
    {
        $value = $this->validated('eventId');

        return is_string($value) ? $value : null;
    }

    /**
     * The status asked for; null where none was sent.
     */
    public function status(): ?InstructorEarningStatus
    {
        $value = $this->validated('status');

        return is_string($value) ? InstructorEarningStatus::from($value) : null;
    }

    /**
     * Whether only the lines questioned, or only the others, were asked for; null where neither was.
     */
    public function questioned(): ?bool
    {
        $value = $this->validated('questioned');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
