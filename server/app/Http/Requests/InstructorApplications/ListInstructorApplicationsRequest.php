<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing instructor applications (docs/design.md EVT-41): only those for one program, or of
 * one status, a page at a time.
 */
#[Describes('Only the applications for this program, by its id.', field: 'programId')]
#[Describes('Only the applications of this status.', field: 'status')]
#[Filter('programId', reads: 'program')]
#[Filter('status')]
final class ListInstructorApplicationsRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'programId' => ['sometimes', 'string', ProgramFields::ID_PATTERN],
            'status' => ['sometimes', Rule::enum(InstructorApplicationStatus::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The program whose applications are asked for; null for any.
     */
    public function programId(): ?string
    {
        $id = $this->validated('programId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only applications of this status; null for any.
     */
    public function status(): ?InstructorApplicationStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? InstructorApplicationStatus::from($status) : null;
    }
}
