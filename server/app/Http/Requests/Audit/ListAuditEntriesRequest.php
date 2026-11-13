<?php

declare(strict_types=1);

namespace App\Http\Requests\Audit;

use App\Enums\AuditEntryKind;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Support\Audit\AuditFilter;
use Carbon\CarbonImmutable;

/**
 * The input of searching the audit trail (docs/design.md AUD-7): a span of time, who acted, the record,
 * the kind of entry, the operation and the request, each optional, and the page.
 */
final class ListAuditEntriesRequest extends ApiRequest
{
    use PagedRequest;

    /** The formats a moment is accepted in: ISO 8601 with an offset or `Z`, whole seconds, milliseconds or microseconds. */
    public const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /** What a public id is. */
    public const string ID_PATTERN = 'regex:/^[A-Za-z0-9]{22,64}$/';

    /**
     * The filters, then the page.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'string', 'date_format:'.self::MOMENT_FORMATS],
            'to' => ['sometimes', 'string', 'date_format:'.self::MOMENT_FORMATS],
            'actorPersonId' => ['sometimes', 'string', self::ID_PATTERN],
            'integrationKeyId' => ['sometimes', 'string', self::ID_PATTERN],
            'recordKind' => ['sometimes', 'string', 'max:60'],
            'recordId' => ['sometimes', 'string', self::ID_PATTERN],
            'kind' => ['sometimes', 'in:'.implode(',', array_map(static fn (AuditEntryKind $kind): string => $kind->value, AuditEntryKind::cases()))],
            'operationId' => ['sometimes', 'string', 'max:80'],
            'requestId' => ['sometimes', 'string', self::ID_PATTERN],
            ...$this->pageRules(),
        ];
    }

    /**
     * The entries asked for.
     */
    public function filter(): AuditFilter
    {
        $kind = $this->text('kind');

        return new AuditFilter(
            from: $this->moment('from'),
            to: $this->moment('to'),
            actorPersonId: $this->text('actorPersonId'),
            integrationKeyId: $this->text('integrationKeyId'),
            recordKind: $this->text('recordKind'),
            recordId: $this->text('recordId'),
            kind: $kind === null ? null : AuditEntryKind::from($kind),
            operationId: $this->text('operationId'),
            requestId: $this->text('requestId'),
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
