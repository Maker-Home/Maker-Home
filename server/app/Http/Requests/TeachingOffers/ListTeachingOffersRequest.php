<?php

declare(strict_types=1);

namespace App\Http\Requests\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Http\Requests\Programs\ProgramFields;
use App\Http\Requests\Sessions\SessionFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing offers to teach (docs/design.md EVT-18): only those for one program, for one session,
 * or of one status, a page at a time.
 */
#[Describes('Only the offers for this program or a session of it, by its id.', field: 'programId')]
#[Describes('Only the offers naming this session, by its id: those for it, and the one whose acceptance made it.', field: 'sessionId')]
#[Describes('Only the offers of this status.', field: 'status')]
#[Filter('programId', reads: 'program')]
#[Filter('sessionId', reads: 'session')]
#[Filter('status')]
final class ListTeachingOffersRequest extends ApiRequest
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
            'sessionId' => ['sometimes', 'string', SessionFields::ID_PATTERN],
            'status' => ['sometimes', Rule::enum(TeachingOfferStatus::class)],
            ...$this->pageRules(),
        ];
    }

    /**
     * The program whose offers are asked for; null for any.
     */
    public function programId(): ?string
    {
        $id = $this->validated('programId');

        return is_string($id) ? $id : null;
    }

    /**
     * The class whose offers are asked for; null for any.
     */
    public function sessionId(): ?string
    {
        $id = $this->validated('sessionId');

        return is_string($id) ? $id : null;
    }

    /**
     * Only offers of this status; null for any.
     */
    public function status(): ?TeachingOfferStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? TeachingOfferStatus::from($status) : null;
    }
}
