<?php

declare(strict_types=1);

namespace App\Http\Requests\InstructorApplications;

use App\Enums\InstructorApplications\InstructorApplicationState;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing instructor applications (EVT-41): only those for one program, or of
 * one status, a page at a time.
 */
#[Describes('Only the applications for this program, by its id.', field: 'programId')]
#[Describes('Only the applications of this status.', field: 'state')]
#[Filter('programId', reads: 'program')]
#[Filter('state')]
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
            'state' => ['sometimes', Rule::enum(InstructorApplicationState::class)],
            ...$this->pageRules(),
        ];
    }

    /** The program whose applications are asked for; null for any. */
    public function programId(): ?string
    {
        $id = $this->validated('programId');

        return is_string($id) ? $id : null;
    }

    /** Only applications of this status; null for any. */
    public function state(): ?InstructorApplicationState
    {
        $status = $this->validated('state');

        return is_string($status) ? InstructorApplicationState::from($status) : null;
    }
}
