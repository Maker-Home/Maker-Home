<?php

declare(strict_types=1);

namespace App\Http\Requests\AccountingPostings;

use App\Enums\Accounting\AccountingPostingState;
use App\Enums\Accounting\AccountingRecordType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing the postings to the books (docs/design.md PAY-15, QBO-6, W-150): each filter
 * optional, and the page.
 */
#[Describes('Only postings in this state.', field: 'state')]
#[Describes('Only postings of records of this type.', field: 'recordType')]
#[Describes('Only the posting of this record, by its id, as a record\'s page asks for its own.', field: 'recordId')]
#[Describes('Only postings of records of this person.', field: 'personId')]
#[Filter('state')]
#[Filter('recordType')]
#[Filter('recordId')]
#[Filter('personId', reads: 'person')]
final class ListAccountingPostingsRequest extends ApiRequest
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
            'state' => ['sometimes', Rule::enum(AccountingPostingState::class)],
            'recordType' => ['sometimes', Rule::enum(AccountingRecordType::class)],
            'recordId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            'personId' => ['sometimes', 'string', 'regex:'.InputIdNames::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The state asked for; null for any.
     */
    public function state(): ?AccountingPostingState
    {
        $state = $this->validated('state');

        return is_string($state) ? AccountingPostingState::from($state) : null;
    }

    /**
     * The type asked for; null for any.
     */
    public function recordType(): ?AccountingRecordType
    {
        $type = $this->validated('recordType');

        return is_string($type) ? AccountingRecordType::from($type) : null;
    }

    /**
     * The record asked for; null for any.
     */
    public function recordId(): ?string
    {
        $id = $this->validated('recordId');

        return is_string($id) ? $id : null;
    }

    /**
     * The person asked for; null for anyone.
     */
    public function personId(): ?string
    {
        $id = $this->validated('personId');

        return is_string($id) ? $id : null;
    }
}
