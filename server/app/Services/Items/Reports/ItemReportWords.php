<?php

declare(strict_types=1);

namespace App\Services\Items\Reports;

use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Items\RecurringItemState;
use App\Enums\Reports\ReportColumnType;
use App\Support\Items\RecurringItemView;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportRowValues;

/**
 * What the storage reports say (docs/design.md SVC-7, REP-1): the written definition of each word the
 * three reports of holdings share, their columns, and a holding's row, and the definitions of the waiting
 * count, of income by item and of the included units, so that each word is defined once and shown the
 * same way in each.
 */
final class ItemReportWords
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
     * The definition of the waiting count of the units of each service (SVC-10).
     */
    public static function waitingNumber(): ReportNumber
    {
        return new ReportNumber('Waiting', 'The entries on the service\'s waitlist made by the end of the day and not ended by then, whether or not a unit was offered to them. A run made before this count was shown has it empty.');
    }

    /**
     * The definitions of the words of income by item.
     *
     * @return list<ReportNumber>
     */
    public static function incomeNumbers(): array
    {
        return [
            new ReportNumber('Item', 'The item a line was for: the item of the holding it charged, or the item itself for one paid once. Items are named as they are now. A unit included with a plan, a role or a certification is charged nothing, so it brings no income and is not here. A line of an invoice brought by import is recorded against its payer, so money on it counts in income by type and under no item.'),
            new ReportNumber('Received', 'What payments paid of the price of the item\'s lines before tax, counted on the day each was received. Credit spent on such a line counts on the day it was spent, and what a void gave back of it as credit is taken from it on the day of the void. Taxes and credit are in income by type.'),
            new ReportNumber('Refunded', 'What refunds gave back of the price of the item\'s lines before tax, counted on the day the money went back.'),
            new ReportNumber('Net', 'What was received less what was refunded.'),
        ];
    }

    /**
     * The definitions of the words of the units included by plan, role and certification (SVC-11).
     *
     * @return list<ReportNumber>
     */
    public static function includedUnitNumbers(): array
    {
        return [
            new ReportNumber('Type', 'What the units are included with: a plan, a role or a certification. Every row an item offers now is listed, and a row taken off since is listed for a day a holding was held under it.'),
            new ReportNumber('Units', 'How many units the row gives: for a plan, to each membership on it, however many people it covers; for a role or a certification, to each person who holds it. Numbers and names are read as they are now, since a row keeps no record of when its number changed.'),
            new ReportNumber('Held', 'The holdings on file by the end of the day, and not undone by then, that had a term given under the row covering the day.'),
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
            new ReportColumn('item', 'Service', ReportColumnType::Text, VisibilityClass::Account),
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
     * @param  RecurringItemView  $view  The holding, read at the moment.
     * @param  RecurringItemState  $state  Where it stood on the day.
     * @param  array<string, string|int|null>  $more  The cells of the report's own columns, by key.
     */
    public static function holdingRow(RecurringItemView $view, RecurringItemState $state, array $more = []): ReportRowValues
    {
        return new ReportRowValues($view->holder->publicId(), [
            'holder' => $view->holder->display_name,
            'item' => $view->item->name,
            'unit' => $view->unit?->number,
            'term' => $view->term->term->value,
            'state' => $state->value,
            'paidThrough' => $view->facts->paidThrough,
            ...$more,
        ]);
    }
}
