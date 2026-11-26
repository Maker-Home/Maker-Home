{{--
    One import run (App\Http\Controllers\Admin\Imports\ShowImportRun). A finished dry run of every record
    ($realRunReady) leads with the real run of its plugin, in the page's header, behind an "are you sure"
    that names the plugin and says it writes, drawn disabled, with the kit's sentence, where
    the person may not start a run (startImportRun). Then why it failed; beside the main column the run's facts with what it made, changed, left
    and was refused (what it would do, for a trial run); in the main column its comparison with the outside
    system, which stacks into one block a line on a phone, and the records it could not place, a page at a
    time, each settled by hand from its row as the API says it can be (admin/imports/unplacedActions.blade.php,
    each drawn disabled where the person may not make its call).

    Undo the link and Mark as resolved act in place (public/assets/parts.js) and redraw the records with
    the run's facts (ShowImportRun::RECORDS). What was done is said as the notice ($notice); a refusal of a
    record's form is drawn in its row ($rowRefusal, for $refusedFor), any other as the notice ($refusal).
    The real run starts another run and goes to its page, so its confirm is a page of its own.
--}}
@php
    use App\Support\Admin\IntegrationWords;
    $source = $sourceName ?? 'that system';
@endphp
<x-layouts.admin title="Import run">
    <x-page-header :title="($run->dryRun ? 'A dry run' : 'A real run').($run->personId !== null ? ' for one person' : '')" :back="route('admin.plugins.show', ['pluginId' => $run->pluginId])" :back-label="$sourceName ?? 'The import plugin'">
        @if ($run->dryRun)
            <span class="badge bg-info-lt me-1" data-testid="dryRun">A dry run changes nothing</span>
        @endif
        <span class="badge {{ IntegrationWords::stateBadge($run->state) }}" data-testid="runState">{{ IntegrationWords::importState($run->state) }}</span>
        @if ($realRunReady)
            <x-slot:actions>
                <x-permitted-action operation="startImportRun" label="Start the real run" testid="realRunForm">
                    <x-confirm-action id="realRun" testid="realRunForm" tone="primary" label="Start the real run" :title="'Start the real import from '.($sourceName ?? 'this system').'?'" confirm="Start the real run" :action="route('admin.plugins.runs.startReal', ['pluginId' => $run->pluginId])" page>
                        <p>A real run reads {{ $source }} again and saves what it finds here. This dry run would add {{ $run->madeCount }} records, change {{ $run->changedCount }} and skip {{ $run->refusedCount }}. The numbers may differ if anything changed there since.</p>
                        <p class="mb-0">It starts immediately and runs in the background.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:actions>
        @endif
    </x-page-header>

    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" notice />
    @endif
    @if ($notice !== null)
        <div class="alert alert-success" role="status" data-mh-notice data-testid="notice">{{ $notice }}</div>
    @endif

    @if ($run->failure !== null)
        <div class="alert alert-danger" role="alert" data-testid="runFailure">
            <h2 class="alert-title h4">The run failed</h2>
            <p class="mb-0">{{ $run->failure }}</p>
        </div>
    @endif

    <x-split>
        <x-slot:side>
            <x-card title="The run" id="factsTitle" part="{{ \App\Http\Controllers\Admin\Imports\ShowImportRun::FACTS }}">
                <dl class="mb-0" data-testid="runFacts">
                    <dt>Imported from</dt>
                    <dd><a href="{{ route('admin.plugins.show', ['pluginId' => $run->pluginId]) }}">{{ $sourceName ?? 'A plugin you may not see' }}</a></dd>
                    @if ($run->personId !== null)
                        <dt>Person</dt>
                        <dd><a href="{{ route('admin.people.show', ['personId' => $run->personId]) }}">Their page</a></dd>
                    @endif
                    <dt>Started by</dt>
                    <dd>@if ($run->startedByPersonId === null) The schedule, or someone you may not see @else <a href="{{ route('admin.people.show', ['personId' => $run->startedByPersonId]) }}">An admin</a> @endif</dd>
                    <dt>Started</dt>
                    <dd><x-moment :at="$run->startedAt" /></dd>
                    <dt>Finished</dt>
                    <dd><x-moment :at="$run->finishedAt" /></dd>
                    <dt>{{ $run->dryRun ? 'Records it would add' : 'Records added' }}</dt>
                    <dd data-testid="madeCount">{{ $run->madeCount }}</dd>
                    <dt>{{ $run->dryRun ? 'Records it would change' : 'Records changed' }}</dt>
                    <dd data-testid="changedCount">{{ $run->changedCount }}</dd>
                    <dt>Records already up to date</dt>
                    <dd data-testid="unchangedCount">{{ $run->unchangedCount }}</dd>
                    <dt>{{ $run->dryRun ? 'Records it would skip' : 'Records skipped' }}</dt>
                    <dd data-testid="refusedCount">{{ $run->refusedCount }}</dd>
                    <dt>Records not matched</dt>
                    <dd>{{ $run->unplacedCount }}</dd>
                    <dt>People who may be duplicates</dt>
                    <dd class="mb-0">{{ $run->possibleDuplicateCount }}</dd>
                </dl>
            </x-card>
        </x-slot:side>

        <x-card :title="'Compared with '.($sourceName ?? 'the system you are importing from')" id="comparisonTitle" flush>
            @if ($run->comparison === [])
                <div class="card-body"><x-empty testid="noComparison">The comparison comes when the run finishes.</x-empty></div>
            @else
                <x-table label="The comparison" :headings="['What', $sourceName ?? 'There', 'Here', 'Difference']" data-testid="comparison">
                    @foreach ($run->comparison as $row)
                        <tr>
                            <td>{{ $row->measure }}</td>
                            <td>{{ $row->source }}</td>
                            <td>{{ $row->here }}</td>
                            <td>
                                @if ($row->here === $row->source)
                                    <span class="badge bg-success-lt">None</span>
                                @else
                                    <span class="badge bg-warning-lt">{{ $row->here - $row->source }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-card>

        <x-card title="Records that need a look" id="unplacedTitle" part="{{ \App\Http\Controllers\Admin\Imports\ShowImportRun::LIST }}" class="mt-3" flush>
            @if ($unplacedRefusal !== null)
                <div class="card-body"><x-refusal :refusal="$unplacedRefusal" /></div>
            @elseif ($unplaced === [])
                <div class="card-body"><x-empty testid="noUnplaced">Nothing needs a look. Every record was matched.</x-empty></div>
            @else
                <x-table label="The records that need a look" :headings="['Reference', 'Type', 'Reason', 'What to do']" actions data-testid="unplaced">
                    @foreach ($unplaced as $record)
                        <tr>
                            <td><code>{{ $record->sourceReference }}</code></td>
                            <td>{{ IntegrationWords::importType($record->type) }}</td>
                            <td>{{ $record->reason }}</td>
                            <td>@include('admin.imports.unplacedActions', ['run' => $run, 'record' => $record, 'cursor' => $cursor, 'refusal' => $refusedFor === $record->sourceReference ? $rowRefusal : null])</td>
                        </tr>
                    @endforeach
                </x-table>
                <x-admin.pager :list="$unplacedPage" :target="\App\Http\Controllers\Admin\Imports\ShowImportRun::LIST" :first="$firstUnplaced" :previous="$previousUnplaced" :next="$nextUnplaced" label="Pages of the records that need a look" footer />
            @endif
        </x-card>
    </x-split>
</x-layouts.admin>
