<?php

declare(strict_types=1);

namespace App\Http\Requests\Feedback;

use App\Enums\Feedback\FeedbackStatus;
use App\Enums\Feedback\FeedbackType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use Illuminate\Validation\Rule;

/**
 * The input of listing feedback reports (docs/design.md ADM-19): only those of one type, of one status,
 * sent from a page whose address holds some text, or sent by one person, a page at a time.
 */
#[Describes('Only the reports of this type.', field: 'type')]
#[Describes('Only the reports that stand so.', field: 'status')]
#[Describes('Only the reports sent from a page whose address holds this text, in any case.', field: 'page')]
#[Describes('Only the reports this person sent. An id that names nobody lists nothing.', field: 'senderId')]
#[Filter('type')]
#[Filter('status')]
#[Filter('page', reads: 'url')]
#[Filter('senderId', reads: 'sender')]
final class ListFeedbackReportsRequest extends ApiRequest
{
    use PagedRequest;

    /** How a person's id is written. */
    private const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'type' => ['sometimes', Rule::enum(FeedbackType::class)],
            'status' => ['sometimes', Rule::enum(FeedbackStatus::class)],
            'page' => ['sometimes', 'string', 'min:1', 'max:200'],
            'senderId' => ['sometimes', 'string', self::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * Only reports of this type; null for any.
     */
    public function type(): ?FeedbackType
    {
        $type = $this->validated('type');

        return is_string($type) ? FeedbackType::from($type) : null;
    }

    /**
     * Only reports that stand so; null for any.
     */
    public function status(): ?FeedbackStatus
    {
        $status = $this->validated('status');

        return is_string($status) ? FeedbackStatus::from($status) : null;
    }

    /**
     * Only reports sent from a page whose address holds this; null for any.
     */
    public function pageText(): ?string
    {
        $page = $this->validated('page');

        return is_string($page) ? $page : null;
    }

    /**
     * The person whose reports are asked for, by public id; null for anyone's.
     */
    public function senderId(): ?string
    {
        $id = $this->validated('senderId');

        return is_string($id) ? $id : null;
    }
}
