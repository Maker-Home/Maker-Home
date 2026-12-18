<?php

declare(strict_types=1);

namespace App\Http\Requests\Audit;

use App\Enums\ActorOrigin;
use App\Enums\AuditEntryType;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\PagedRequest;
use App\Models\Settings\Setting;
use App\Services\Lists\DayRanges;
use App\Support\Api\InputIdNames;
use App\Support\Audit\AuditFilter;
use App\Support\Contract\DayRange;
use App\Support\Contract\Describes;
use App\Support\Contract\Filter;
use App\Support\RequestIds;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * The input of searching the audit trail (docs/design.md AUD-7): a span of time or a preset of days, who
 * acted, where the work that acted started, the integration key or personal token it was done with, the record, the type of entry, the
 * operation, the request, the person the entries are about and the system setting they are about, each
 * optional, and the page.
 */
#[Describes('Only entries at or after this time.', field: 'from')]
#[Describes('Only entries before this time.', field: 'to')]
#[Describes(DayRange::DESCRIPTION, field: 'datePreset', checkedBeyondRules: true)]
#[Describes('Only what this person did.', field: 'actorPersonId')]
#[Describes('Only what work that started in one of these places did, by their values with a comma between, as `request,commandLine`: `request` for a call to the API or a sign-in page, `commandLine` for a command run on the server, `job` for a queued or scheduled job and `import` for an import (AUD-4). Left out for every origin.', field: 'actorOrigin')]
#[Describes('Only what was done with this integration key.', field: 'integrationKeyId')]
#[Describes('Only what was done with this personal token, revoked or ended since or not.', field: 'personalTokenId')]
#[Describes('Only entries about this type of record. Used with recordId.', field: 'recordType')]
#[Describes('Only entries about this record.', field: 'recordId')]
#[Describes('Only entries of this type.', field: 'type')]
#[Describes('Only entries made through this operation.', field: 'operationId')]
#[Describes('Only entries this request led to (LOG-2).', field: 'requestId')]
#[Describes('Only entries about this person: what was done to their record, what they did and what was done for them, under their id and the ids of the records merged into theirs.', field: 'aboutPersonId')]
#[Describes('Only entries about the system setting of this key: every value it was given, changed or put back to its default, across the rows that held it.', field: 'settingKey')]
#[Filter('from', reads: 'at')]
#[Filter('to', reads: 'at')]
#[Filter('datePreset', reads: 'at')]
#[DayRange(from: 'from', to: 'to', preset: 'datePreset', moments: true)]
#[Filter('actorPersonId', reads: 'actor')]
#[Filter('actorOrigin', reads: 'actor')]
#[Filter('integrationKeyId', reads: 'credential')]
#[Filter('personalTokenId', reads: 'credential')]
#[Filter('recordType', reads: 'record')]
#[Filter('recordId', reads: 'record')]
#[Filter('type')]
#[Filter('operationId')]
#[Filter('requestId')]
#[Filter('aboutPersonId', reads: 'record')]
#[Filter('settingKey', reads: 'record')]
final class ListAuditEntriesRequest extends ApiRequest
{
    use DayRangeFields;
    use PagedRequest;

    /** The formats a moment is accepted in: ISO 8601 with an offset or `Z`, whole seconds, milliseconds or microseconds. */
    public const string MOMENT_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /** One origin of the work that acted, as `actorOrigin` names it. */
    private const string ORIGIN = '(?:request|commandLine|job|import)';

    /** What a public id is. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The filters, then the page.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'from' => ['sometimes', 'string', 'date_format:'.self::MOMENT_FORMATS],
            'to' => ['sometimes', 'string', 'date_format:'.self::MOMENT_FORMATS],
            ...$this->presetRules(),
            'actorPersonId' => ['sometimes', 'string', self::ID_PATTERN],
            'actorOrigin' => ['sometimes', 'string', 'max:64', 'regex:/^'.self::ORIGIN.'(?:,'.self::ORIGIN.')*$/'],
            'integrationKeyId' => ['sometimes', 'string', self::ID_PATTERN],
            'personalTokenId' => ['sometimes', 'string', self::ID_PATTERN],
            'recordType' => ['sometimes', 'string', 'max:60'],
            'recordId' => ['sometimes', 'string', self::ID_PATTERN],
            'type' => ['sometimes', 'in:'.implode(',', array_map(static fn (AuditEntryType $type): string => $type->value, AuditEntryType::cases()))],
            'operationId' => ['sometimes', 'string', 'max:80'],
            'requestId' => ['sometimes', 'string', 'regex:'.RequestIds::PATTERN],
            'aboutPersonId' => ['sometimes', 'string', self::ID_PATTERN],
            'settingKey' => ['sometimes', 'string', 'max:100', 'regex:/^[a-z][A-Za-z0-9]*$/'],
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
     * The person whose doings are asked for, as sent.
     *
     * @return ?string Null when no person was named.
     */
    public function actorPersonId(): ?string
    {
        return $this->text('actorPersonId');
    }

    /**
     * The record whose history is asked for, as sent: its type and its id.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function record(): array
    {
        return [$this->text('recordType'), $this->text('recordId')];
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
     * The entries asked for, a preset's span resolved now.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     * @param  list<string>  $mergedPersonIds  The ids of the records merged into the person the entries
     *                                         are about, whose entries are theirs too (MEM-14, R73).
     * @param  list<string>  $mergedActorIds  The ids of the records merged into the person who acted.
     * @param  list<string>  $mergedRecordIds  Where the record asked for is a person, the ids of the
     *                                         records merged into theirs.
     */
    public function filter(DayRanges $ranges, array $mergedPersonIds = [], array $mergedActorIds = [], array $mergedRecordIds = []): AuditFilter
    {
        $type = $this->text('type');
        [$from, $to] = $this->rangeMoments($ranges);

        return new AuditFilter(
            from: $from,
            to: $to,
            actorPersonId: $this->text('actorPersonId'),
            actorOrigins: self::actorOrigins($this->text('actorOrigin')),
            integrationKeyId: $this->text('integrationKeyId'),
            personalTokenId: $this->text('personalTokenId'),
            recordType: $this->text('recordType'),
            recordId: $this->text('recordId'),
            type: $type === null ? null : AuditEntryType::from($type),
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
     * The origins `actorOrigin` names, each once, in the order of the origins; none for every origin. The
     * audit trail's report reads its parameter of the same name the same way.
     *
     * @param  ?string  $sent  The field as sent and accepted; null where it was not.
     * @return list<ActorOrigin>
     */
    public static function actorOrigins(?string $sent): array
    {
        $named = $sent === null ? [] : explode(',', $sent);

        return array_values(array_filter(ActorOrigin::cases(), static fn (ActorOrigin $origin): bool => in_array($origin->value, $named, true)));
    }

    /**
     * The entries of one system setting, as the trail names it: by its key, which every one of its
     * entries carries. The audit trail's report names it the same way.
     *
     * @param  ?string  $key  The setting's key as sent.
     * @return ?array{type: string, field: string, value: string}
     */
    public static function settingNamed(?string $key): ?array
    {
        return $key === null ? null : ['type' => (new Setting)->getAuditRecordType(), 'field' => Str::camel(Setting::NAMING_FIELD), 'value' => $key];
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
}
