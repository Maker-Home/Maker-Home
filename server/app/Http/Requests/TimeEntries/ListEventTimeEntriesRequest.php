<?php

declare(strict_types=1);

namespace App\Http\Requests\TimeEntries;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Events\EventFields;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;

/**
 * The input of listing a class's time entries (docs/design.md INS-2): one meeting's alone, where asked,
 * and the page.
 */
#[Describes('Only the entries at this meeting of the class.', field: 'meetingId')]
#[Filter('meetingId')]
final class ListEventTimeEntriesRequest extends ApiRequest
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
            'meetingId' => ['sometimes', 'string', EventFields::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The meeting asked for; null where none was sent.
     */
    public function meetingId(): ?string
    {
        $value = $this->validated('meetingId');

        return is_string($value) ? $value : null;
    }
}
