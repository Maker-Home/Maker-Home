<?php

declare(strict_types=1);

namespace App\Http\Requests\Audit;

use App\Enums\System\LogLevel;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\PagedRequest;
use App\Services\Lists\DayRanges;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\RequestIds;
use App\Support\System\LogFilter;
use Illuminate\Validation\Validator;

/**
 * The input of searching the stored log (LOG-4, LOG-5): a span of time or a preset of
 * days, a request, a person, the lowest level, one line's id and the fingerprint of the errors that are one
 * item of the system faults list, each optional, and the page.
 */
#[Describes('Only lines at or after this time.', field: 'from')]
#[Describes('Only lines before this time.', field: 'before')]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only lines of this request.', field: 'requestId')]
#[Describes('Only lines about what this person did.', field: 'personId')]
#[Describes('Only the line of this id.', field: 'logEntryId')]
#[Describes('Only the errors of this fingerprint, which are one task of the system faults list.', field: 'fingerprint')]
#[Describes('Only lines at this level or above.', field: 'level')]
#[Filter('from', reads: 'at')]
#[Filter('before', reads: 'at')]
#[Filter('datePreset', reads: 'at')]
#[DayRange(from: 'from', to: 'before', preset: 'datePreset', moments: true)]
#[Filter('requestId')]
#[Filter('personId', reads: 'context')]
#[Filter('logEntryId', reads: 'id')]
#[Filter('fingerprint')]
#[Filter('level')]
final class ListLogEntriesRequest extends ApiRequest
{
    use DayRangeFields;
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
            'from' => ['sometimes', 'string', 'date_format:'.ListAuditEntriesRequest::MOMENT_FORMATS],
            'before' => ['sometimes', 'string', 'date_format:'.ListAuditEntriesRequest::MOMENT_FORMATS],
            ...$this->presetRules(),
            'requestId' => ['sometimes', 'string', 'regex:'.RequestIds::PATTERN],
            'personId' => ['sometimes', 'string', ListAuditEntriesRequest::ID_PATTERN],
            'logEntryId' => ['sometimes', 'string', ListAuditEntriesRequest::ID_PATTERN],
            'fingerprint' => ['sometimes', 'string', 'regex:/^[0-9a-f]{64}$/'],
            'level' => ['sometimes', 'in:'.implode(',', array_map(static fn (LogLevel $level): string => $level->value, LogLevel::cases()))],
            ...$this->pageRules(),
        ];
    }

    /**
     * The check the rules cannot state: a preset is not sent beside a moment.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return $this->presetCheck();
    }

    /**
     * The lines asked for, a preset's span resolved now.
     */
    public function filter(DayRanges $ranges): LogFilter
    {
        $level = $this->text('level');
        [$from, $to] = $this->rangeMoments($ranges);

        return new LogFilter(
            from: $from,
            to: $to,
            requestId: $this->text('requestId'),
            personId: $this->text('personId'),
            level: $level === null ? null : LogLevel::from($level),
            id: $this->text('logEntryId'),
            fingerprint: $this->text('fingerprint'),
        );
    }

    /**
     * A text field as sent, or null when it was not.
     */
    private function text(string $field): ?string
    {
        $value = $this->validated($field);

        return is_string($value) ? $value : null;
    }
}
