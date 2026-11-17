{{--
    A run's result, as readReportRun answers it for the person (App\Http\Controllers\Admin\Reports\ShowReport,
    REP-3, REP-7, REP-8, REP-9): how many rows; a row for each, each cell as its column's type writes it
    and an empty or hidden one as a dash; for a run grouped by a column, how many rows each group holds;
    then a Total row with each column that is added up, a money column's totals one for each currency; and,
    where the period before was asked, its totals in a row of their own. A run cut short says so and that
    it must be narrowed to export it; a report of personal data that the person may not export says what
    exporting it needs.
--}}
@use('App\Http\Controllers\Admin\Reports\ReportWords')
@php
    $types = [];
    foreach ($result->columns as $column) {
        $types[$column->key] = $column->type;
    }
    $grouped = $run->groupBy !== null;
    $headings = array_map(static fn (\App\ApiClient\ReportColumnDefinition $column): string => $column->title, $result->columns);
    if ($grouped) {
        $headings[] = 'Rows';
    }
    $totals = ReportWords::totals($result->totals, $types);
    $previous = $result->previousTotals === null ? null : ReportWords::totals($result->previousTotals, $types);
    $totalRow = static function (string $label, array $shown) use ($result, $grouped): array {
        $cells = [];
        foreach ($result->columns as $index => $column) {
            $cells[] = $index === 0 ? $label.(isset($shown[$column->key]) ? ': '.$shown[$column->key] : '') : ($shown[$column->key] ?? '');
        }
        if ($grouped) {
            $cells[] = '';
        }

        return $cells;
    };
@endphp
<div class="card-body">
    <p class="mb-0" data-testid="rowCount">{{ $result->rowCount === 1 ? '1 row' : number_format($result->rowCount).' rows' }}</p>
    @if ($result->truncated)
        <div class="alert alert-warning mt-2 mb-0" role="status" data-testid="runTruncated">This run found more rows than one run keeps, so not every row is shown. Narrow the report to export it.</div>
    @elseif (! $mayExport)
        <p class="text-secondary mt-2 mb-0" data-testid="exportNeedsPermission">Exporting this report needs the permission to export personal data.</p>
    @endif
</div>
@if ($result->rows === [])
    <div class="card-body">
        <x-empty testid="noRows">No rows match.</x-empty>
    </div>
@else
    <x-table :label="'Rows of the report'" :headings="$headings" data-testid="resultRows">
        @foreach ($result->rows as $row)
            <tr data-testid="resultRow">
                @foreach ($row->cells as $cell)
                    <td>{{ ReportWords::cell($types[$cell->column] ?? '', $cell->value, $cell->currency) }}</td>
                @endforeach
                @if ($grouped)
                    <td>{{ $row->groupCount === null ? ReportWords::EMPTY : number_format($row->groupCount) }}</td>
                @endif
            </tr>
        @endforeach
        @if ($totals !== [])
            <tr data-testid="totalRow">
                @foreach ($totalRow('Total', $totals) as $text)
                    <td><strong>{{ $text }}</strong></td>
                @endforeach
            </tr>
        @endif
        @if ($previous !== null)
            <tr data-testid="previousRow">
                @foreach ($totalRow('Previous period', $previous) as $text)
                    <td>{{ $text }}</td>
                @endforeach
            </tr>
        @endif
    </x-table>
@endif
