{{--
    The rows of a table a plugin describes (INT-6, API-5), one page of them: each cell by its column's type,
    a moment in the organization's time, money in its currency, a yes or no in words, a status with its
    tone, and a record of the system's as a link to its page, a person by the kit's person link; a cell of
    a record the API gave no mention of, or of no record, is drawn as a dash. Under it, where $pager holds,
    the pages of the table, each a link to the plugin's page with the table's key and its cursor.
--}}
@php
    use App\ApiClient\PluginCellType;
    use App\ApiClient\PluginTone;
    use App\Http\Controllers\Admin\Plugins\ShowPlugin;
    use App\Support\Admin\MoneyAmount;
    use App\Support\Admin\PluginPage;
    $table = $section->table;
    $at = static fn (?string $cursor): ?string => $cursor === null ? null : route('admin.plugins.show', ['pluginId' => $pluginId, ...$kept, ShowPlugin::SECTION => $section->key, ShowPlugin::SECTION_CURSOR => $cursor]);
@endphp
@if ($table->items === [])
    <div class="card-body"><x-empty testid="pluginTableEmpty">Nothing to show.</x-empty></div>
@else
    <x-table :label="$section->title ?? 'The rows'" :headings="array_map(static fn ($column): string => $column->heading, $table->columns)" data-testid="pluginTableRows">
        @foreach ($table->items as $row)
            @php($cells = array_column(array_map(static fn ($cell): array => ['column' => $cell->column, 'cell' => $cell], $row->cells), 'cell', 'column'))
            <tr>
                @foreach ($table->columns as $column)
                    @php($cell = $cells[$column->key] ?? null)
                    <td>
                        @if ($cell === null)
                            <span class="text-secondary">—</span>
                        @elseif ($column->type === PluginCellType::Moment)
                            <x-moment :at="$cell->at" />
                        @elseif ($column->type === PluginCellType::Money && $cell->money !== null)
                            {{ MoneyAmount::shown($cell->money->amount, $cell->money->currency) }}
                        @elseif ($column->type === PluginCellType::Boolean && $cell->boolean !== null)
                            {{ $cell->boolean ? 'Yes' : 'No' }}
                        @elseif ($column->type === PluginCellType::Status && $cell->text !== null)
                            <x-status :tone="match ($cell->tone) { PluginTone::Good => 'success', PluginTone::Warning => 'warning', PluginTone::Fault => 'danger', default => 'neutral' }">{{ $cell->text }}</x-status>
                        @elseif ($column->type === PluginCellType::Reference && $cell->person !== null)
                            <x-person-link :person="$cell->person" />
                        @elseif ($column->type === PluginCellType::Reference && $cell->reference !== null && PluginPage::recordRoute($cell->recordType) !== null)
                            <a href="{{ route(PluginPage::recordRoute($cell->recordType)[0], [PluginPage::recordRoute($cell->recordType)[1] => $cell->reference->id]) }}" data-testid="pluginRecordLink">{{ $cell->reference->name }}</a>
                        @elseif ($column->type === PluginCellType::Reference && $cell->reference !== null)
                            {{ $cell->reference->name }}
                        @elseif ($column->type === PluginCellType::Number && $cell->number !== null)
                            {{ $cell->number }}
                        @elseif ($cell->text !== null)
                            {{ $cell->text }}
                        @else
                            <span class="text-secondary">—</span>
                        @endif
                    </td>
                @endforeach
            </tr>
        @endforeach
    </x-table>
    @if ($pager)
        <x-pager :list="$table" :first="$table->previousCursor === null ? null : route('admin.plugins.show', ['pluginId' => $pluginId, ...$kept])" :previous="$at($table->previousCursor)" :next="$at($table->nextCursor)" :label="'Pages of '.lcfirst($section->title ?? 'the table')" target="pluginSections" footer />
    @endif
@endif
