<?php

declare(strict_types=1);

namespace App\Http\Requests\Reimbursements;

use App\Enums\Reimbursements\ReimbursementMethod;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Validation\Rule;

/**
 * The input of listing every reimbursement request (docs/design.md PAY-76, PAY-78): one person's, one class's,
 * those of one way, or those standing some ways, where asked, and the page.
 */
#[Describes('Only the requests of this person. An id that names nobody lists nothing.', field: 'personId')]
#[Describes('Only the requests on this class. An id that names no class lists nothing.', field: 'eventId')]
#[Describes('Only requests that stand one of these ways, by their values with a comma between, as `waiting` or `approved,voided`. Left out for every request.', field: 'state')]
#[Describes('Only the requests paid back this way: as approved once approved, and as asked before.', field: 'method')]
#[Describes('`true` for only the requests that name a class, as Instructor pay reads them, `false` for only those that name none. Left out for both.', field: 'onClass')]
#[Filter('personId', reads: 'person')]
#[Filter('onClass', reads: 'event')]
#[Filter('eventId', reads: 'event')]
#[Filter('method')]
#[Filter('state')]
final class ListReimbursementRequestsRequest extends ApiRequest
{
    use PagedRequest;
    use ReimbursementRequestStates;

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
            'method' => ['sometimes', Rule::enum(ReimbursementMethod::class)],
            'onClass' => ['sometimes', new QueryBoolean],
            ...$this->stateRules(),
            ...$this->pageRules(),
        ];
    }

    /**
     * The person asked for; null where none was sent.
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
     * The way asked for; null where none was sent.
     */
    public function way(): ?ReimbursementMethod
    {
        $value = $this->validated('method');

        return is_string($value) ? ReimbursementMethod::from($value) : null;
    }

    /**
     * Only the requests that name a class, or only those that name none; null for both.
     */
    public function onClass(): ?bool
    {
        $value = $this->validated('onClass');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }
}
