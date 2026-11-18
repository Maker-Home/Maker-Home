<?php

declare(strict_types=1);

namespace App\Http\Requests\Audit;

use App\Enums\System\LogLevel;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\System\LogFilter;
use Carbon\CarbonImmutable;

/**
 * The input of searching the stored log (docs/design.md LOG-4, R107): a span of time, a request, a
 * person, the lowest level and one line's id, each optional, and the page.
 */
#[Describes('Only lines at or after this time.', field: 'from')]
#[Describes('Only lines before this time.', field: 'to')]
#[Describes('Only lines of this request.', field: 'requestId')]
#[Describes('Only lines about what this person did.', field: 'personId')]
#[Describes('Only the line of this id.', field: 'id')]
#[Describes('Only lines at this level or above.', field: 'level')]
#[Filter('from', reads: 'at')]
#[Filter('to', reads: 'at')]
#[Filter('requestId')]
#[Filter('personId', reads: 'context')]
#[Filter('id')]
#[Filter('level')]
final class ListLogEntriesRequest extends ApiRequest
{
    use PagedRequest;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'string', 'date_format:'.ListAuditEntriesRequest::MOMENT_FORMATS],
            'to' => ['sometimes', 'string', 'date_format:'.ListAuditEntriesRequest::MOMENT_FORMATS],
            'requestId' => ['sometimes', 'string', ListAuditEntriesRequest::ID_PATTERN],
            'personId' => ['sometimes', 'string', ListAuditEntriesRequest::ID_PATTERN],
            'id' => ['sometimes', 'string', ListAuditEntriesRequest::ID_PATTERN],
            'level' => ['sometimes', 'in:'.implode(',', array_map(static fn (LogLevel $level): string => $level->value, LogLevel::cases()))],
            ...$this->pageRules(),
        ];
    }

    /**
     * The lines asked for.
     */
    public function filter(): LogFilter
    {
        $level = $this->text('level');

        return new LogFilter(
            from: $this->moment('from'),
            to: $this->moment('to'),
            requestId: $this->text('requestId'),
            personId: $this->text('personId'),
            level: $level === null ? null : LogLevel::from($level),
            id: $this->text('id'),
        );
    }

    /**
     * A text field as sent, or null when it was not.
     *
     * @param  string  $field  The field.
     */
    private function text(string $field): ?string
    {
        $value = $this->validated($field);

        return is_string($value) ? $value : null;
    }

    /**
     * A moment field in UTC, or null when it was not sent.
     *
     * @param  string  $field  The field.
     */
    private function moment(string $field): ?\DateTimeImmutable
    {
        $value = $this->text($field);

        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toDateTimeImmutable();
    }
}
