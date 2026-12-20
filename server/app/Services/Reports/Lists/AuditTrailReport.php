<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\People\PersonRepository;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\AuditClass;
use App\Enums\AuditEntryType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\Audit\ListAuditEntriesRequest;
use App\Models\People\Person;
use App\Services\Audit\AuditReader;
use App\Support\Api\PageRequest;
use App\Support\Audit\AuditEntryView;
use App\Support\Audit\AuditFieldChange;
use App\Support\Audit\AuditFilter;
use App\Support\Audit\AuditPage;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The audit trail, declared as a report (docs/design.md REP-3, AUD-7, ADM-1), so it can be saved as a
 * view, exported and sent on a schedule: the entries the list `listAuditEntries` gives, under its filters
 * by the same names, the newest first, read through the trail's own reader a page at a time. It needs
 * the permission that reads the audit trail, and holds personal data.
 *
 * Each entry gives each field's name and an ordinary field's values, and never a sensitive or a secret
 * value (R159): a run is kept, read again and exported, so a value whose sight depends on who reads it
 * today is left out of it ({@see NoSensitiveValues}). As the list shows an entry to anyone it lets in,
 * naming people by their ids, a row is about nobody, and every caller who may run the report is given
 * every row. As the list does, an entry made by or for a person whose record was merged since names
 * the person kept. A run for a day before today holds the entries made by that day's end.
 */
final readonly class AuditTrailReport implements ReportDefinition
{
    /**
     * @param  AuditReader  $reader  The trail.
     * @param  PersonRepository  $people  The records merged into a person, and the person a merged record's id leads to.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     */
    public function __construct(
        private AuditReader $reader,
        private PersonRepository $people,
        private ListFilters $filters,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'auditTrail';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Audit trail';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every change by the end of a day: when, who, through which operation, to which record, and what changed.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Entry', 'One change to one record, or one reading that is recorded, as the audit trail keeps it. Entries are only ever added.'),
            new ReportNumber('Changes', 'Each field the entry changed, by name. An ordinary field is shown with its value before and after. A sensitive or a secret field is named and its values are never shown.'),
            new ReportNumber('Person', 'People are named by their ids. Where a person\'s record was merged into another since, the person kept is named.'),
        ];
    }

    /**
     * The filters of the audit trail's list, by their names there.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('from', 'Only entries at or after this moment, written as ISO 8601 with its offset.'),
            new ReportParameter('to', 'Only entries before this moment, written as ISO 8601 with its offset.'),
            ReportParameter::datePreset(ListAuditEntriesRequest::class),
            new ReportParameter('actorPersonId', 'Only what this person did, by their id.'),
            new ReportParameter('actorOrigin', 'Only what work that started in one of these places did, by their values with a comma between: request for a call to the API or a sign-in page, commandLine for a command run on the server, job for a queued or scheduled job, import for an import. Left out for every origin.'),
            new ReportParameter('integrationKeyId', 'Only what was done with this integration key, by its id.'),
            new ReportParameter('personalTokenId', 'Only what was done with this personal token, by its id.'),
            new ReportParameter('recordType', 'Only entries about this type of record. Used with recordId.'),
            new ReportParameter('recordId', 'Only entries about this record, by its id.'),
            new ReportParameter('type', 'Only entries of this type.', array_map(static fn (AuditEntryType $type): string => $type->value, AuditEntryType::cases())),
            new ReportParameter('operationId', 'Only entries made through this operation.'),
            new ReportParameter('requestId', 'Only entries this request led to.'),
            new ReportParameter('transactionId', 'Only entries this transaction committed, by its id.'),
            new ReportParameter('aboutPersonId', 'Only entries about this person, by their id: what was done to their record, what they did and what was done for them.'),
            new ReportParameter('settingKey', 'Only entries about the system setting of this key.'),
        ];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('id', 'Entry', ReportColumnType::Text),
            new ReportColumn('at', 'When', ReportColumnType::Text),
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('actor', 'Actor', ReportColumnType::Text),
            new ReportColumn('actorPersonId', 'Person', ReportColumnType::Text),
            new ReportColumn('integrationKeyId', 'Integration key', ReportColumnType::Text),
            new ReportColumn('forPersonId', 'For person', ReportColumnType::Text),
            new ReportColumn('operationId', 'Operation', ReportColumnType::Text),
            new ReportColumn('recordType', 'Record type', ReportColumnType::Text),
            new ReportColumn('recordId', 'Record', ReportColumnType::Text),
            new ReportColumn('changes', 'Changes', ReportColumnType::Text),
            new ReportColumn('requestId', 'Request', ReportColumnType::Text),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that reads the audit trail.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemAuditEntryView];
    }

    /**
     * It holds personal data: who did what, and the ordinary values of people's records.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * No row is about a person, so no class is asked of one; a row would tell what the admin class does.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Admin;
    }

    /**
     * A past day tells nothing the entries do not.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * The entries the list gives under the filters, made by the query's moment, the newest first: a page
     * of the trail's reader at a time. A filter the list would refuse finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     *
     * @throws \LogicException Where the reader refuses a page it was asked for in its range.
     * @throws \JsonException When an entry's changes are not JSON.
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListAuditEntriesRequest, $query->parameters)) {
            return [];
        }
        $filter = $this->filter($query);
        $allowance = new NoSensitiveValues;
        $rows = [];
        $cursor = null;
        do {
            $page = $this->reader->read($filter, $allowance, new PageRequest($cursor, AuditReader::MAXIMUM_LIMIT));
            if (! $page instanceof AuditPage) {
                throw new \LogicException('The audit trail refused a page of its own.');
            }
            $named = [];
            foreach ($page->entries as $entry) {
                array_push($named, ...array_filter([$entry->actor->personId, $entry->actor->forPersonId], static fn (?string $id): bool => $id !== null));
            }
            $keptFor = $this->people->resolveMergedIds(array_values(array_unique($named)));
            foreach ($page->entries as $entry) {
                $rows[] = new ReportRowValues(null, self::cells($entry, $keptFor));
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $rows;
    }

    /**
     * The trail's filter for the query, as the list builds it from the same fields: a person asked for
     * by `aboutPersonId` or `actorPersonId`, or as the record asked for, under their id and the ids of
     * the records merged into theirs, and never past the query's moment.
     *
     * @param  ReportQuery  $query  The day, and the list's filters, already accepted.
     */
    private function filter(ReportQuery $query): AuditFilter
    {
        $about = $query->parameter('aboutPersonId');
        $actor = $query->parameter('actorPersonId');
        $recordType = $query->parameter('recordType');
        $recordId = $query->parameter('recordId');
        $type = $query->parameter('type');

        return new AuditFilter(
            from: ListFilters::moment($query->parameter('from')),
            to: ListFilters::before(ListFilters::moment($query->parameter('to')), $query->at),
            actorPersonId: $actor,
            actorOrigins: ListAuditEntriesRequest::actorOrigins($query->parameter('actorOrigin')),
            integrationKeyId: $query->parameter('integrationKeyId'),
            personalTokenId: $query->parameter('personalTokenId'),
            recordType: $recordType,
            recordId: $recordId,
            type: $type === null ? null : AuditEntryType::from($type),
            operationId: $query->parameter('operationId'),
            requestId: $query->parameter('requestId'),
            aboutPersonId: $about,
            mergedPersonIds: $about === null ? [] : $this->people->getMergedIds($about),
            mergedActorIds: $actor === null ? [] : $this->people->getMergedIds($actor),
            mergedRecordIds: $recordId !== null && $recordType === (new Person)->getAuditRecordType() ? $this->people->getMergedIds($recordId) : [],
            recordNamed: ListAuditEntriesRequest::settingNamed($query->parameter('settingKey')),
            transactionId: $query->parameter('transactionId'),
        );
    }

    /**
     * An entry's cells.
     *
     * @param  AuditEntryView  $entry  The entry, with no sensitive value shown.
     * @param  array<string, string>  $keptFor  The person kept, for each id of a record merged since.
     * @return array<string, string|null>
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private static function cells(AuditEntryView $entry, array $keptFor): array
    {
        $actor = $entry->actor;

        return [
            'id' => $entry->id,
            'at' => \DateTimeImmutable::createFromInterface($entry->at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
            'type' => $entry->type->value,
            'actor' => $actor->type->value,
            'actorPersonId' => $actor->personId === null ? null : ($keptFor[$actor->personId] ?? $actor->personId),
            'integrationKeyId' => $actor->integrationKeyId,
            'forPersonId' => $actor->forPersonId === null ? null : ($keptFor[$actor->forPersonId] ?? $actor->forPersonId),
            'operationId' => $actor->operationId,
            'recordType' => $entry->recordType,
            'recordId' => $entry->recordId,
            'changes' => implode('; ', array_map(self::change(...), $entry->changes)),
            'requestId' => $actor->requestId,
        ];
    }

    /**
     * One field's change as a cell writes it: its name, and for an ordinary field its value before and
     * after, each as JSON, a side the change has not left empty.
     *
     * @param  AuditFieldChange  $change  The change.
     *
     * @throws \JsonException When a value cannot be written as JSON.
     */
    private static function change(AuditFieldChange $change): string
    {
        if (! $change->shown || $change->auditClass !== AuditClass::Ordinary) {
            return $change->field;
        }
        $written = static fn (bool $has, string|int|bool|null $value): string => $has ? json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';

        return $change->field.': '.$written($change->hasBefore, $change->before).' → '.$written($change->hasAfter, $change->after);
    }
}
