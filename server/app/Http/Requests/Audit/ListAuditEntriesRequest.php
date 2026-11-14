<?php

declare(strict_types=1);

namespace App\Http\Requests\Audit;

use App\Enums\AuditEntryKind;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\PagedRequest;
use App\Models\Settings\Setting;
use App\Support\Audit\AuditFilter;
use App\Support\Contract\Describes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The input of searching the audit trail (docs/design.md AUD-7): a span of time, who acted, the record,
 * the kind of entry, the operation, the request, the person the entries are about and the system setting
 * they are about, each optional, and the page.
 */
#[Describes('Only entries at or after this time.', field: 'from')]
#[Describes('Only entries before this time.', field: 'to')]
#[Describes('Only what this person did.', field: 'actorPersonId')]
#[Describes('Only what was done with this integration key.', field: 'integrationKeyId')]
#[Describes('Only entries about this kind of record. Used with recordId.', field: 'recordKind')]
#[Describes('Only entries about this record.', field: 'recordId')]
#[Describes('Only entries of this kind.', field: 'kind')]
#[Describes('Only entries made through this operation.', field: 'operationId')]
#[Describes('Only entries this request led to (LOG-2).', field: 'requestId')]
#[Describes('Only entries about this person: what was done to their record, what they did and what was done for them, under their id and the ids of the records merged into theirs.', field: 'aboutPersonId')]
#[Describes('Only entries about the system setting of this key: every value it was given, changed or put back to its default, across the rows that held it.', field: 'settingKey')]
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
            'aboutPersonId' => ['sometimes', 'string', self::ID_PATTERN],
            'settingKey' => ['sometimes', 'string', 'max:100', 'regex:/^[a-z][A-Za-z0-9]*$/'],
            ...$this->pageRules(),
        ];
    }

    /**
     * The person whose doings are asked for, as sent.
     *
     * @return ?string Null when no person was named.
     */
    public function actorPersonId(): ?string
    {
        return $this->text('actorPersonId');
    }

    /**
     * The record whose history is asked for, as sent: its kind and its id.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function record(): array
    {
        return [$this->text('recordKind'), $this->text('recordId')];
    }

    /**
     * The person the entries asked for are about, as sent.
     *
     * @return ?string Null when no person was named.
     */
    public function aboutPersonId(): ?string
    {
        return $this->text('aboutPersonId');
    }

    /**
     * The entries asked for.
     *
     * @param  list<string>  $mergedPersonIds  The ids of the records merged into the person the entries
     *                                         are about, whose entries are theirs too (MEM-14, R73).
     * @param  list<string>  $mergedActorIds  The ids of the records merged into the person who acted.
     * @param  list<string>  $mergedRecordIds  Where the record asked for is a person, the ids of the
     *                                         records merged into theirs.
     */
    public function filter(array $mergedPersonIds = [], array $mergedActorIds = [], array $mergedRecordIds = []): AuditFilter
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
            aboutPersonId: $this->aboutPersonId(),
            mergedPersonIds: $mergedPersonIds,
            mergedActorIds: $mergedActorIds,
            mergedRecordIds: $mergedRecordIds,
            recordNamed: self::settingNamed($this->text('settingKey')),
        );
    }

    /**
     * The entries of one system setting, as the trail names it: by its key, which every one of its
     * entries carries.
     *
     * @param  ?string  $key  The setting's key as sent.
     * @return ?array{kind: string, field: string, value: string}
     */
    private static function settingNamed(?string $key): ?array
    {
        return $key === null ? null : ['kind' => (new Setting)->auditRecordKind(), 'field' => Str::camel(Setting::NAMING_FIELD), 'value' => $key];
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
