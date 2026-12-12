<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\Reports\ListReport;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\RetiredFilter;
use App\Http\Requests\Tools\ListToolsRequest;
use App\Models\Tools\Tool;
use App\Services\Areas\Areas;
use App\Services\Places\PlaceResources;
use App\Services\Tools\Tools;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The list of tools, declared as a report (docs/design.md REP-3, ADM-1, ACC-29), so it can be saved as a
 * view, exported and sent on a schedule: every tool on file by the end of a day, those not retired or the retired
 * ones alone, by name, under the filters of the list `listTools` by the same names. It reads its rows through the
 * list's own query ({@see Tools::listQuery()}), each value checked by the list's own rules, and each row
 * as the list answers it ({@see PlaceResources::toolRows()}), so whether a tool is in service, and the mark
 * in force, are as the list works them out now. It needs the permission that views tools, and holds no
 * personal data: a row is about a tool and names nobody.
 *
 * An area's steward may hold the permission for their own areas alone, and the list gives them those
 * tools alone; a report is kept, shared and sent, so it is never given a narrower list, and is run only
 * by a caller who holds the permission for every record ({@see WholeReport}).
 */
final readonly class ToolListReport implements ListReport, WholeReport
{
    /** How many tools are read at once. */
    private const int BATCH = 500;

    /**
     * @param  Tools  $tools  The list's own query.
     * @param  Areas  $areas  The area a filter names, and the areas inside it.
     * @param  PlaceResources  $resources  Each row, as the list answers it.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     */
    public function __construct(
        private Tools $tools,
        private Areas $areas,
        private PlaceResources $resources,
        private ListFilters $filters,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'toolList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Tools';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every tool on file by the end of a day, with its area and whether it is in service.';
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
            new ReportNumber('In service', 'A tool is out of service when it, or the area it is in, was taken out of service and not put back.'),
        ];
    }

    /**
     * The filters of the list of tools, by their names there.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('areaId', 'Only the tools in this area and in every area inside it, by its id.'),
            new ReportParameter('inService', 'Only the tools in service, with true; only those out of service, by their own mark or a mark of their area or an area above it, with false.', ['true', 'false']),
            new ReportParameter(RetiredFilter::FIELD, 'Only the tools retired, with true; only those not retired, with false or left out.', ['true', 'false']),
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
            new ReportColumn('name', 'Name', ReportColumnType::Text),
            new ReportColumn('area', 'Area', ReportColumnType::Text),
            new ReportColumn('inService', 'In service', ReportColumnType::Boolean),
            new ReportColumn('outOfServiceSince', 'Out of service since', ReportColumnType::Text),
            new ReportColumn('outOfServiceReason', 'Reason', ReportColumnType::Text),
            new ReportColumn('retiredAt', 'Retired', ReportColumnType::Text),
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
     * The permission that views tools.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::AccessToolView];
    }

    /**
     * It holds no personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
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
     * No row is about a person; the class is a name's, asked of none.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * A past day tells when each tool was made, which the list shows already.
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
     * The tools on file at the query's moment that the list's filters keep, in the list's order, read a
     * batch at a time, each batch's areas read together. A filter the list would refuse, or an area not
     * on file, finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListToolsRequest, $query->parameters)) {
            return [];
        }
        $areaId = $query->parameter('areaId');
        $area = $areaId === null ? null : $this->areas->record($areaId);
        if ($areaId !== null && $area === null) {
            return [];
        }
        $inService = $query->parameter('inService');
        $tools = $this->tools->listQuery(
            null,
            $area === null ? null : $this->areas->keysWithin([$area->public_id]),
            $inService === null ? null : $inService === 'true',
            $query->parameter(RetiredFilter::FIELD) === 'true',
        )->where('tools.created_at', '<=', $query->atText());
        $rows = [];
        foreach ($tools->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Tool> $batch */
            $batch = array_values($chunk->all());
            foreach ($this->resources->toolRows($batch) as $tool) {
                $rows[] = new ReportRowValues(null, [
                    'name' => $tool->name,
                    'area' => $tool->area?->name,
                    'inService' => $tool->inService,
                    'outOfServiceSince' => self::moment($tool->outOfServiceSince),
                    'outOfServiceReason' => $tool->outOfServiceReason,
                    'retiredAt' => self::moment($tool->retiredAt),
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * A moment as a cell writes it, in UTC; null for none.
     *
     * @param  ?\DateTimeInterface  $moment  The moment.
     */
    private static function moment(?\DateTimeInterface $moment): ?string
    {
        return $moment === null ? null : \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
