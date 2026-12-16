<?php

declare(strict_types=1);

namespace App\Http\Requests\Feedback;

use App\Enums\Feedback\FeedbackStatus;
use App\Enums\Feedback\FeedbackType;
use App\Support\Api\InputIdNames;
use Illuminate\Validation\Rule;

/**
 * The fields that say which feedback reports the list keeps (docs/design.md ADM-19, ADM-1): only those of one
 * type, of one status, sent from a page whose address holds some text, or sent by one person, as the list and
 * a report's place in it both read them.
 */
trait FeedbackListFields
{
    /** How a person's id is written. */
    private const string SENDER_ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'type' => ['sometimes', Rule::enum(FeedbackType::class)],
            'status' => ['sometimes', Rule::enum(FeedbackStatus::class)],
            'page' => ['sometimes', 'string', 'min:1', 'max:200'],
            'senderId' => ['sometimes', 'string', self::SENDER_ID_PATTERN],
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
