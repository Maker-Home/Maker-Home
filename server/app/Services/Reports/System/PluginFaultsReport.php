<?php

declare(strict_types=1);

namespace App\Services\Reports\System;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\PluginFaultType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Integrations\PluginFaults;
use App\Services\Memberships\MembershipDays;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The plugins' faults over a period (docs/design.md REP-4, INT-11, REP-9): for each plugin and type of
 * fault, how many there were in the period and when the last was. It is read from the plugins' faults in
 * one statement ({@see PluginFaults::countedBetween()}) and stores nothing; no summary, no action and
 * nothing a call carried is read. Faults are purged after the days of the setting `pluginFaultKeepDays`,
 * so a period older than that counts what is left. It is compared with the period before.
 *
 * A row is about a plugin and names nobody, so it holds no personal data. It is run only by a caller who
 * holds the plugins' permission for every record ({@see WholeReport}).
 */
final readonly class PluginFaultsReport implements WholeReport
{
    /**
     * @param  PluginFaults  $faults  The plugins' faults.
     * @param  MembershipDays  $days  Where the period starts, and the day of the last fault.
     */
    public function __construct(
        private PluginFaults $faults,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'pluginFaults';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Plugin faults';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each plugin and type of fault, how many times in the period it threw an error, timed out or gave an answer it may not give, and when it last did.';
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
            new ReportNumber('Plugin', 'Each plugin with a fault in the period, by its name.'),
            new ReportNumber('Type', 'How it failed: it threw an error, it timed out, or it gave an answer it may not give.'),
            new ReportNumber('Faults', 'The faults of that type in the period. Faults are deleted after the days the setting '.IntegrationSettings::FAULT_KEEP_DAYS.' gives, so a period older than that counts only those left.'),
            new ReportNumber('Last', 'The day of the last of them.'),
        ];
    }

    /**
     * It has no parameter of its own.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
    }

    /**
     * Its columns: the faults are totaled.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('plugin', 'Plugin', ReportColumnType::Text),
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('faults', 'Faults', ReportColumnType::Integer, totaled: true),
            new ReportColumn('last', 'Last', ReportColumnType::Date),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
    }

    /**
     * It sets the period before beside its own.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that reads the plugins.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemPluginFaultView];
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
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
    }

    /**
     * A past day tells nothing of a person.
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
     * One row for each plugin and type with a fault in the period, by the plugin's name and then the type.
     *
     * @param  ReportQuery  $query  The days and the moment.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $rows = [];
        foreach ($this->faults->countedBetween($this->days->startOf($query->from), $query->at, $limit + 1) as $row) {
            $type = PluginFaultType::tryFrom($row->type);
            $rows[] = new ReportRowValues(null, [
                'plugin' => $row->plugin,
                'type' => $type === null ? $row->type : self::words($type),
                'faults' => (int) $row->faults,
                'last' => $this->days->dayOf(new \DateTimeImmutable($row->last_at)),
            ]);
        }

        return $rows;
    }

    /**
     * A type of fault in words.
     *
     * @param  PluginFaultType  $type  The type.
     */
    private static function words(PluginFaultType $type): string
    {
        return match ($type) {
            PluginFaultType::Threw => 'Threw an error',
            PluginFaultType::TimedOut => 'Timed out',
            PluginFaultType::Nonsense => 'Invalid answer',
        };
    }
}
