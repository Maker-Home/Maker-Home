<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\People\PersonRecords;
use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\Access\ListAccessRecordsRequest;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\Hardware\Hardware;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessRecordFilters;
use App\Services\Access\AccessRecords;
use App\Services\Areas\Areas;
use App\Services\Hardware\HardwareService;
use App\Services\Tools\Tools;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The access record, declared as a report (docs/design.md REP-3, ADM-1, ACC-13), so it can be saved as a
 * view, exported and sent on a schedule: every check on file by the end of a day, newest first, under the
 * filters of the list `listAccessRecords` by the same names. It reads its rows through the list's own
 * query ({@see AccessRecords::listQuery()}), each value checked by the list's own rules. It needs the
 * permission that reads the access record, and holds personal data.
 *
 * It lists the checks made with start alone, since an ask acted on nothing (ACC-14), unless the filter
 * `action` asks for the asks, where the list without that filter gives both.
 *
 * A row with a person is that person's, of the class `name`, and is given only to a caller who may see
 * their name; a row with no person names nobody. The tool, the area and the hardware are each given only
 * to a reader who holds the permission that views them, as the list gives them, and are empty for anyone
 * else ({@see ReportColumn::$shownWith}). The tool and the area are where the hardware was located at the
 * check, the hardware is the piece whose key asked, each by its name now. No row holds what was scanned:
 * the record keeps only the type of credential.
 *
 * An area's steward may hold the permission for their own areas alone, and the list gives them the
 * checks of those areas alone. The engine checks a row by its person and not by its area, and a row with
 * no person is given to anyone who may run the report, so the report is never given a narrower list: it
 * is run only by a caller who holds the permission for every record ({@see WholeReport}).
 */
final readonly class AccessRecordListReport implements ListReport, WholeReport
{
    /** How many checks are read at once. */
    private const int BATCH = 500;

    /**
     * @param  AccessRecords  $records  The list's own query.
     * @param  PersonRecords  $people  The person a filter names.
     * @param  Tools  $tools  The tool a filter names.
     * @param  Areas  $areas  The area a filter names, and the areas inside it.
     * @param  HardwareService  $hardware  The piece of hardware a filter names.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     */
    public function __construct(
        private AccessRecords $records,
        private PersonRecords $people,
        private Tools $tools,
        private Areas $areas,
        private HardwareService $hardware,
        private ListFilters $filters,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'accessRecordList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Access records';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every check at a door or a tool recorded by the end of a day: when, who, where, by which credential, and whether it let them in and why.';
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
            new ReportNumber('Reason', 'Why the check let the person in or refused them, as the access decision gave it.'),
        ];
    }

    /**
     * The filters of the access record's list, by their names there and in its order.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('personId', 'Only the checks of this person, by their id.'),
            new ReportParameter('toolId', 'Only the checks made at this tool, by its id.', asks: Permission::AccessToolView),
            new ReportParameter('areaId', 'Only the checks made at this area, at an area inside it, or at a tool of either, by its id.', asks: Permission::AccessAreaView),
            new ReportParameter('hardwareId', 'Only the checks this piece of hardware asked for, by its id.', asks: Permission::AccessHardwareView),
            new ReportParameter('action', 'Only the checks made with this action: start, acted on, or ask, acted on nothing. Left out for start.', ['start', 'ask']),
            new ReportParameter('allowed', 'Only the checks that allowed, with true; only those that refused, with false.', ['true', 'false']),
            new ReportParameter('reason', 'Only the checks refused for this reason.', array_values(array_map(static fn (AccessReason $reason): string => $reason->value, array_filter(AccessReason::cases(), static fn (AccessReason $reason): bool => $reason !== AccessReason::None)))),
            new ReportParameter('agreementsNotAsked', 'Only the checks that let in a member who came from the import without asking the agreements the place requires, with true; only the others, with false.', ['true', 'false']),
            new ReportParameter('checkedAtFrom', 'Only the checks answered at or after this moment, written as ISO 8601 with its offset.'),
            new ReportParameter('checkedAtBefore', 'Only the checks answered before this moment, written as ISO 8601 with its offset.'),
            ReportParameter::datePreset(ListAccessRecordsRequest::class),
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
            new ReportColumn('checkedAt', 'Checked at', ReportColumnType::Text),
            new ReportColumn('person', 'Person', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('tool', 'Tool', ReportColumnType::Text, shownWith: Permission::AccessToolView),
            new ReportColumn('area', 'Area', ReportColumnType::Text, shownWith: Permission::AccessAreaView),
            new ReportColumn('hardware', 'Hardware', ReportColumnType::Text, shownWith: Permission::AccessHardwareView),
            new ReportColumn('allowed', 'Allowed', ReportColumnType::Boolean),
            new ReportColumn('reason', 'Reason', ReportColumnType::Text),
            new ReportColumn('agreementsNotAsked', 'Agreements not asked', ReportColumnType::Boolean),
            new ReportColumn('credentialType', 'Credential', ReportColumnType::Text),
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
     * The permission that reads the access record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessAccessRecordView];
    }

    /**
     * It holds personal data: who checked in where and when.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * Its list's operation asks nothing for everyone beside the report's own permission.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function listPermissions(): array
    {
        return [];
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
     * A row tells that its person was checked, which the list gives only beside their name.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past day tells nothing the checks do not.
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
     * The checks on file at the query's moment that the list's filters keep, in the list's order, read a
     * batch at a time, each batch's people, tools, areas, keys and hardware read together. A filter the list would refuse, or one that
     * names a record not on file, finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filters, a preset already turned into its bounds.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListAccessRecordsRequest, $query->parameters)) {
            return [];
        }
        $filters = $this->filtersOf($query);
        if ($filters === null) {
            return [];
        }
        $rows = [];
        $checks = $this->records->listQuery($filters)->where('access_records.created_at', '<=', $query->atText());
        foreach ($checks->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<AccessRecord> $batch */
            $batch = array_values($chunk->all());
            $people = AccessRecords::byKey(Person::query(), array_map(static fn (AccessRecord $record): ?int => $record->person_id, $batch));
            $tools = AccessRecords::byKey(Tool::query(), array_map(static fn (AccessRecord $record): ?int => $record->tool_id, $batch));
            $areas = AccessRecords::byKey(Area::query(), array_map(static fn (AccessRecord $record): ?int => $record->area_id, $batch));
            $keys = AccessRecords::byKey(IntegrationKey::query(), array_map(static fn (AccessRecord $record): ?int => $record->integration_key_id, $batch));
            $pieces = AccessRecords::byKey(Hardware::query(), array_map(static fn (IntegrationKey $key): ?int => $key->hardware_id, array_values($keys)));
            foreach ($batch as $record) {
                $person = $record->person_id === null ? null : $people[$record->person_id] ?? null;
                if ($record->person_id !== null && $person === null) {
                    continue;
                }
                $rows[] = new ReportRowValues($person?->publicId(), [
                    'checkedAt' => $record->checked_at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z'),
                    'person' => $person?->display_name,
                    'tool' => $record->tool_id === null ? null : ($tools[$record->tool_id] ?? null)?->name,
                    'area' => $record->area_id === null ? null : ($areas[$record->area_id] ?? null)?->name,
                    'hardware' => self::pieceOf($record, $keys, $pieces)?->name,
                    'allowed' => $record->allowed,
                    'reason' => $record->reason?->value,
                    'agreementsNotAsked' => $record->agreements_not_asked,
                    'credentialType' => $record->credential_type?->value,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * The piece of hardware whose key asked for a check; null for none.
     *
     * @param  AccessRecord  $record  The check.
     * @param  array<int, IntegrationKey>  $keys  The batch's keys, by row key.
     * @param  array<int, Hardware>  $pieces  The batch's hardware, by row key.
     */
    private static function pieceOf(AccessRecord $record, array $keys, array $pieces): ?Hardware
    {
        $key = $record->integration_key_id === null ? null : $keys[$record->integration_key_id] ?? null;

        return $key?->hardware_id === null ? null : $pieces[$key->hardware_id] ?? null;
    }

    /**
     * The list's filters for the query, each record a filter names found as the list finds it; null
     * where one names a record not on file, which keeps every check out, as the list does. The caller
     * holds the permission for every record, so no area limit is kept to.
     *
     * @param  ReportQuery  $query  The day, and the list's filters, already accepted.
     */
    private function filtersOf(ReportQuery $query): ?AccessRecordFilters
    {
        $personId = $query->parameter('personId');
        $toolId = $query->parameter('toolId');
        $areaId = $query->parameter('areaId');
        $hardwareId = $query->parameter('hardwareId');
        $person = $personId === null ? null : $this->people->find($personId);
        $tool = $toolId === null ? null : $this->tools->record($toolId);
        $area = $areaId === null ? null : $this->areas->record($areaId);
        $piece = $hardwareId === null ? null : $this->hardware->find($hardwareId);
        if (($personId !== null && $person === null) || ($toolId !== null && $tool === null)
            || ($areaId !== null && $area === null) || ($hardwareId !== null && $piece === null)) {
            return null;
        }
        $allowed = $query->parameter('allowed');
        $reason = $query->parameter('reason');
        $action = $query->parameter('action');
        $notAsked = $query->parameter('agreementsNotAsked');

        return new AccessRecordFilters(
            null,
            $area === null ? null : $this->areas->keysWithin([$area->public_id]),
            $person,
            $tool,
            $piece,
            $allowed === null ? null : $allowed === 'true',
            $reason === null ? null : AccessReason::from($reason),
            ListFilters::moment($query->parameter('checkedAtFrom')),
            ListFilters::moment($query->parameter('checkedAtBefore')),
            action: $action === null ? AccessAction::Start : AccessAction::from($action),
            agreementsNotAsked: $notAsked === null ? null : $notAsked === 'true',
        );
    }
}
