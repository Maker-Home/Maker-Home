{{--
    One import run's page (App\Http\Controllers\Admin\Imports\ShowImportRun), a record's page with no field of
    its own under its head (<x-record-head>, the part #runHead), which stays in view: the way back and stepping
    through its plugin's runs ($steps), its type as its title, a full run, an incremental run or a run for one
    person, and in the head's line where it stands, in its tone, with "A dry run changes nothing" for a dry run. It has no Save and no More. Where Save
    would stand, a finished full dry run of every record ($realRunReady) offers the real run of its plugin, behind an
    "are you sure" that names the plugin and says it writes, drawn disabled, with the kit's sentence, where the
    person may not start a run (startImportRun). The real run starts another run and goes to its page, so its
    confirm is a page of its own; it carries the idempotency key the page drew ($realRunKey), so a second
    press is answered with the run the first started. Then why it failed, and the sections: the run's facts with what it made,
    changed, left and was refused (what it would do, for a dry run), its type and, for an incremental run, the
    moment it read changes since; for a full run alone, its comparison with the outside system, which stacks
    into one block a line on a phone, since an incremental run compares nothing; and the records it could not place, a page at a time, each
    settled by hand from its row as the API says it can be (admin/imports/unplacedActions.blade.php, each drawn
    disabled where the person may not make its call). A run under way shows what was read when the page was
    drawn.

    Undo the link and Mark as resolved act in place (public/assets/parts.js) and redraw the records with
    the run's facts (ShowImportRun::RECORDS). What was done is said by the page's notice (<x-notices>); a refusal of a
    record's form is drawn in its row ($rowRefusal, for $refusedFor), any other by the page's notice.
--}}
@php
    use App\ApiClient\ImportRunType;
    use App\Http\Controllers\Admin\Imports\ShowImportRun;
    use App\Support\Admin\IntegrationWords;
    $source = $sourceName ?? 'that system';
    $title = ShowImportRun::title($run);
    $full = $run->type === ImportRunType::Full;
    $sections = [ShowImportRun::FACTS => 'The run', ...($full ? ['runComparison' => 'Compared with '.($sourceName ?? 'the source')] : []), ShowImportRun::LIST => 'Records that need a look'];
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="runHead" :tone="IntegrationWords::stateTone($run->state)"
                   :sections="$sections">
        <x-slot:line>
            @if ($run->dryRun)
                <x-status tone="info" class="me-1" data-testid="dryRun">A dry run changes nothing</x-status>
            @endif
            <x-status :tone="IntegrationWords::stateTone($run->state)" data-testid="runState">{{ IntegrationWords::importState($run->state) }}</x-status>
        </x-slot:line>
        @if ($realRunReady)
            <x-slot:act>
                <x-permitted-action operation="startImportRun" label="Start the real run" testid="realRunForm" small>
                    <x-confirm-action id="realRun" testid="realRunForm" tone="primary" small label="Start the real run" :title="'Start the real import from '.($sourceName ?? 'this system').'?'" confirm="Start the real run" :action="route('admin.plugins.runs.startReal', ['pluginId' => $run->pluginId])" page>
                        <x-slot:fields><input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $realRunKey }}"></x-slot:fields>
                        <p>A real run reads {{ $source }} again and saves what it finds here. This dry run would add {{ $run->madeCount }} records, change {{ $run->changedCount }} and skip {{ $run->refusedCount }}. The numbers may differ if anything changed there since.</p>
                        <p class="mb-0">It starts immediately and runs in the background.</p>
                    </x-confirm-action>
                </x-permitted-action>
            </x-slot:act>
        @endif
    </x-record-head>

    <div class="mh-record">
        @if ($run->failure !== null)
            <x-alert tone="danger" title="The run failed" data-testid="runFailure">
                <p class="mb-0">{{ $run->failure }}</p>
            </x-alert>
        @endif
        <x-record-section id="runFacts" title="The run" card testid="sectionRun" data-mh-part>
            <dl class="mb-0" data-testid="runFacts">
                <dt>Imported from</dt>
                <dd><a href="{{ route('admin.plugins.show', ['pluginId' => $run->pluginId]) }}">{{ $sourceName ?? 'A plugin you may not see' }}</a></dd>
                @if ($run->personId !== null)
                    <dt>Person</dt>
                    <dd><a href="{{ route('admin.people.show', ['personId' => $run->personId]) }}">Their page</a></dd>
                @endif
                <dt>Type</dt>
                <dd data-testid="runType">{{ IntegrationWords::importRunType($run->type) }}</dd>
                @if ($run->changedSince !== null)
                    <dt>Changes since</dt>
                    <dd data-testid="changedSince"><x-moment :at="$run->changedSince" /></dd>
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
        </x-record-section>

        @if ($full)
        <x-record-section id="runComparison" :title="'Compared with '.($sourceName ?? 'the system you are importing from')" card flush testid="sectionComparison">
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
                                    <x-status tone="success">None</x-status>
                                @else
                                    <span class="badge bg-warning-lt">{{ $row->here - $row->source }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
        </x-record-section>
        @endif

        <x-record-section id="unplacedList" title="Records that need a look" card flush testid="sectionRecords" data-mh-part>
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
        </x-record-section>
    </div>
</x-layouts.admin>
