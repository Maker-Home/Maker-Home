<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionRequests;

use App\Enums\SessionRequests\SessionRequestStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The input of listing session requests (docs/design.md EVT-17): only those for one program, of one status,
 * or only suggestions or only asks for a program, a page at a time.
 */
#[Describes('Only the requests for this program, by its id, a suggestion put under it among them.', field: 'programId')]
#[Describes('Only the requests of this status.', field: 'status')]
#[Describes('`true` for only suggestions, `false` for only asks for a program. Left out for both.', field: 'suggestion')]
#[Filter('programId', reads: 'program')]
#[Filter('status')]
#[Filter('suggestion')]
final class ListSessionRequestsRequest extends ApiRequest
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
            'status' => ['sometimes', Rule::enum(SessionRequestStatus::class)],
            'suggestion' => ['sometimes', new QueryBoolean],
            ...$this->pageRules(),
        ];
    }

    /**
     * The program whose requests are asked for; null for any.
     */
    public function programId(): ?string
    {
        $id = $this->validated('programId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only requests of this status; null for any.
     */
    public function status(): ?SessionRequestStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? SessionRequestStatus::from($status) : null;
    }

    /**
     * Only suggestions, or only asks for a program; null for both.
     */
    public function suggestion(): ?bool
    {
        $value = $this->validated('suggestion');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
