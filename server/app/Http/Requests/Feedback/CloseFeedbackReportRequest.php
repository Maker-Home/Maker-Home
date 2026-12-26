<?php

declare(strict_types=1);

namespace App\Http\Requests\Feedback;

use App\Enums\Feedback\FeedbackClose;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use Illuminate\Validation\Rule;

/**
 * The input of closing a feedback report (ADM-19): as done or as declined.
 */
#[Describes('How it is closed.', field: 'resolution')]
#[Example(['resolution' => 'done'])]
final class CloseFeedbackReportRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['resolution' => ['required', Rule::enum(FeedbackClose::class)]];
    }

    /**
     * How it is closed.
     */
    public function closeAs(): FeedbackClose
    {
        return FeedbackClose::from((string) $this->validated('resolution'));
    }
}
