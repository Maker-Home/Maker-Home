<?php

declare(strict_types=1);

namespace App\Services\Services\Reports;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Services\ServiceHoldingState;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportRowValues;
use App\Support\Services\ServiceHoldingView;

/**
 * What the three storage reports of holdings say alike (docs/design.md SVC-7, REP-1): the written
 * definition of each word they share, their columns, and a holding's row, so that each word is defined
 * once and shown the same way in each.
 */
final class ServiceReportWords
{
    /**
     * The definitions of the words every report of holdings uses.
     *
     * @return list<ReportNumber>
     */
    public static function holdingNumbers(): array
    {
        return [
            new ReportNumber('On file', 'A holding is on file from the moment it was taken, assigned or brought by an import. What was recorded of it later, a payment, an ending asked for, a take undone or a unit found empty, counts from the moment it was recorded.'),
            new ReportNumber('State', 'Where the holding stood at the end of the day, or now for today: active while paid for, or taken and its first charge not yet paid; grace during the service\'s grace after its last paid day; expired after that, its unit still occupied until it is found empty; ended once its take was undone, its unit was found empty, or ending it was asked for and what was paid ran out.'),
            new ReportNumber('Paid through', 'The last day paid for, by the payments recorded by the end of the day. Empty while nothing is paid yet.'),
            new ReportNumber('Grace', 'The service\'s grace as it is set now. A change to it is not kept with the day it was made, so a run for a past day counts that day by today\'s grace. Names of services and numbers of units are shown as they are now.'),
        ];
    }

    /**
     * The columns every report of holdings shows, in order.
     *
     * @return list<ReportColumn>
     */
    public static function holdingColumns(): array
    {
        return [
            new ReportColumn('holder', 'Holder', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('service', 'Service', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('unit', 'Unit', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('term', 'Term', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('state', 'State', ReportColumnType::Text, VisibilityClass::Account),
            new ReportColumn('paidThrough', 'Paid through', ReportColumnType::Date, VisibilityClass::Account),
        ];
    }

    /**
     * How many days from one day through another, both counted: 1 where they are the same day, and 0
     * where the first is after the last.
     *
     * @param  string  $from  The first day, `Y-m-d`.
     * @param  string  $to  The last day, `Y-m-d`.
     */
    public static function daysThrough(string $from, string $to): int
    {
        $zone = new \DateTimeZone('UTC');
        $first = \DateTimeImmutable::createFromFormat('!Y-m-d', $from, $zone);
        $last = \DateTimeImmutable::createFromFormat('!Y-m-d', $to, $zone);
        if ($first === false || $last === false || $first > $last) {
            return 0;
        }

        return (int) $first->diff($last)->days + 1;
    }

    /**
     * A holding's row, about its holder, with the cells of {@see holdingColumns()} and any more given.
     *
     * @param  ServiceHoldingView  $view  The holding, read at the moment.
     * @param  ServiceHoldingState  $state  Where it stood on the day.
     * @param  array<string, string|int|null>  $more  The cells of the report's own columns, by key.
     */
    public static function holdingRow(ServiceHoldingView $view, ServiceHoldingState $state, array $more = []): ReportRowValues
    {
        return new ReportRowValues($view->holder->publicId(), [
            'holder' => $view->holder->name,
            'service' => $view->service->name,
            'unit' => $view->unit?->number,
            'term' => $view->term->term->value,
            'state' => $state->value,
            'paidThrough' => $view->facts->paidThrough,
            ...$more,
        ]);
    }
}
