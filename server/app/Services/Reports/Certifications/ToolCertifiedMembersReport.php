<?php

declare(strict_types=1);

namespace App\Services\Reports\Certifications;

use App\Contracts\Access\AccessCertifications;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * How many members are certified for each tool now (docs/design.md REP-4, ACC-2 step 7, CERT-2, CERT-6,
 * P5): for every tool not retired, how many people with a membership in good standing or grace lack none
 * of the certifications the access check asks at that tool, as the access check would answer at the
 * moment the report is run. Whether a person lacks one is the access decision's own rule, asked of it
 * ({@see AccessDecision::certifiedAt()}), with what each tool asks read as the check reads it. The
 * decision is made for now, so the report takes no day ({@see ReportPeriodType::Now}). It is the
 * certification step alone: a person counted here may still be refused at the tool for an agreement not signed, an
 * age line, or the tool being out of service.
 *
 * Each tool's asks are read once; the people are read a batch at a time, each batch's standings and
 * holdings read together. A row is about a tool and names nobody, so the report holds no personal data;
 * it asks the permission that views holdings for every record ({@see WholeReport}), since a count over
 * everyone's holdings tells a steward or an instructor limited to their own more than that. It stores
 * nothing.
 */
final readonly class ToolCertifiedMembersReport implements WholeReport
{
    /** How many people are read together. */
    private const int BATCH = 500;

    /**
     * @param  AccessDecision  $decision  The rule of the certification step.
     * @param  AccessCertifications  $certifications  What each tool asks, as the access check reads it.
     * @param  MembershipStatuses  $statuses  Where each person stood at the moment.
     */
    public function __construct(
        private AccessDecision $decision,
        private AccessCertifications $certifications,
        private MembershipStatuses $statuses,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'toolCertifiedMembers';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Members certified for each tool';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each tool, how many members in good standing or grace hold every certification it asks, as certifications stand when the report is run. It is by certification alone: a certified member can still be refused for an agreement not signed, an age line or the tool being out of service.';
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
            new ReportNumber('Tool', 'Each tool not retired.'),
            new ReportNumber('Certified members', 'The people whose membership is in good standing or grace when the report is run who hold, current or due for renewal, every certification the tool lists and every one an area it is in marks as required, and one of an area\'s certifications where it asks any one of them.'),
        ];
    }

    /**
     * It takes none.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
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
            new ReportColumn('tool', 'Tool', ReportColumnType::Text),
            new ReportColumn('certifiedMembers', 'Certified members', ReportColumnType::Integer),
        ];
    }

    /**
     * It shows the state as it stands when it is run, and takes no day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Now;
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
     * The permission that views holdings, held for every record.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::CertificationsCertificationHoldingView, Permission::CertificationsCertificationHoldingMineView];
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
     * It is never run for a past day.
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
     * One row for each tool not retired, by name, with the members certified for it at the query's
     * moment, which is the moment the report is run.
     *
     * @param  ReportQuery  $query  The day and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        /** @var list<Tool> $tools */
        $tools = Tool::query()->whereNull('retired_at')->orderBy('name')->orderBy('id')->limit($limit + 1)->get()->all();
        if ($tools === []) {
            return [];
        }
        $asked = [];
        $counts = [];
        foreach ($this->certifications->listRequiredByPlace($tools) as $at => $asks) {
            $asked[$tools[$at]->id] = $asks;
            $counts[$tools[$at]->id] = 0;
        }
        $people = Person::query()->whereNull('merged_into_person_id')->orderBy('id');
        foreach ($people->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Person> $batch */
            $batch = array_values($chunk->all());
            $statuses = $this->statuses->getStatusesAt($batch, $query->at);
            $members = array_values(array_filter($batch, static fn (Person $person): bool => in_array($statuses[$person->id] ?? null, [MembershipStatus::Good, MembershipStatus::Grace], true)));
            if ($members === []) {
                continue;
            }
            foreach ($this->decision->certifiedAt($asked, $members, $query->at) as $toolKey => $certified) {
                $counts[$toolKey] += count($certified);
            }
        }
        $rows = [];
        foreach ($tools as $tool) {
            $rows[] = new ReportRowValues(null, ['tool' => $tool->name, 'certifiedMembers' => $counts[$tool->id]]);
        }

        return $rows;
    }
}
