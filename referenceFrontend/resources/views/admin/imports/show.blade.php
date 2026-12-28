{{--
    One import run's page (MIG-3, MIG-6), a record's page with no field of its own under its head, which stays
    in view: the way back and stepping through its plugin's runs ($steps), its type as its title, and in the
    head's line where it stands, in its tone, with "A dry run changes nothing" for a dry run. It has no Save
    and no More. Where Save would stand, a finished full dry run of every record ($realRunReady) offers the
    real run of its plugin, behind an "are you sure" that names the plugin and says it writes, drawn disabled,
    with the kit's sentence, where the person may not start a run. The real run starts another run and goes
    to its page, so its confirm is a page of its own; it carries the idempotency key the page drew
    ($realRunKey), so a second press is answered with the run the first started. Then why it failed, and the
    sections: the run's facts, its type and, for an incremental run, the moment it read changes since; for a
    full run alone, its comparison with the outside system ($comparison, every page of the run's include), which stacks into one block a line on a phone,
    since an incremental run compares nothing; and the records it could not place, a page at a time. Each
    names its record, linked to its page here where it has one, a person by the kit's person link, the
    source's name for it where none is here, and its source reference where it has no name; under it the
    moment that tells it apart. Then its type, its reason with the fields that differ, and what to do: the
    linking by hand from its row as the API says it can be, or else the step, linked to the page here or
    to the record at the source where it is done there; and the record at the source, opening in a new
    tab, labelled by the plugin's name, or "Open at the source" where the person may not read the plugin.
    A dash stands where there is nothing. A run under way shows what was read when the page
    was drawn. Undo the link acts in place and redraws the records with the run's facts
    (ShowImportRun::RECORDS). What was done is said by the page's notice; a refusal of a record's form is
    drawn in its row ($rowRefusal, for $refusedFor), any other by the page's notice.
--}}
@php
    use App\ApiClient\ImportRunType;
    use App\ApiClient\ImportStepPlace;
    use App\ApiClient\PluginReferenceType;
    use App\Http\Controllers\Admin\Imports\ShowImportRun;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\PluginPage;
    $source = $sourceName ?? 'that system';
    $currentPerson = app(\App\Services\Admin\CurrentPerson::class);
    // A value that differs is drawn as a moment where it is one, as the API writes a moment, and as text otherwise.
    $momentOf = static fn (?string $value): ?\DateTimeImmutable => $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value) === 1 ? new \DateTimeImmutable($value) : null;
    $title = ShowImportRun::title($run);
    $full = $run->type === ImportRunType::Full;
    $sections = [ShowImportRun::DETAILS => 'The run', ...($full ? ['runComparison' => 'Compared with '.($sourceName ?? 'the source')] : []), ShowImportRun::LIST => 'Records that need a look'];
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
            @if ($comparison === [])
                <div class="card-body"><x-empty testid="noComparison">The comparison comes when the run finishes.</x-empty></div>
            @else
                <x-table label="The comparison" :headings="['What', $sourceName ?? 'There', 'Here', 'Difference']" data-testid="comparison">
                    @foreach ($comparison as $row)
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
                <x-table label="The records that need a look" :headings="['Record', 'Type', 'Reason', 'What to do', 'Source']" data-testid="unplaced">
                    @foreach ($unplaced as $record)
                        @php
                            $route = $record->record !== null ? PluginPage::recordRoute($record->recordType) : null;
                            $recordPage = $route !== null ? route($route[0], [$route[1] => $record->record->id]) : null;
                            $isPerson = $record->recordType === PluginReferenceType::Person && $record->person !== null;
                            $personPage = $record->person !== null && $currentPerson->mayOpenPersonUnread($record->person->id) ? route('admin.people.show', ['personId' => $record->person->id]) : null;
                            $stepPage = $record->record !== null ? $recordPage : $personPage;
                        @endphp
                        <tr>
                            <td data-testid="unplacedRecord">
                                @if ($isPerson)
                                    <x-person-link :person="$record->person" />
                                @elseif ($record->record !== null || $record->name !== null)
                                    @if ($recordPage !== null)
                                        <a href="{{ $recordPage }}" data-testid="unplacedRecordLink">{{ $record->record->name }}</a>
                                    @else
                                        {{ $record->record->name ?? $record->name }}
                                    @endif
                                    @if ($record->person !== null && in_array($record->type, ['memberships', 'registrations'], true))
                                        for <x-person-link :person="$record->person" />
                                    @endif
                                @else
                                    <code>{{ $record->sourceReference }}</code>
                                @endif
                                @if ($record->at !== null)
                                    <div class="text-secondary small"><x-moment :at="$record->at" :day="in_array($record->type, ['invoices', 'payments'], true)" /></div>
                                @endif
                            </td>
                            <td>{{ IntegrationWords::importType($record->type) }}</td>
                            <td>
                                {{ $record->reason }}
                                @if ($record->differences !== [])
                                    <dl class="small mt-1 mb-0" data-testid="unplacedDifferences">
                                        @foreach ($record->differences as $difference)
                                            <dt>{{ IntegrationWords::differenceField($difference->field) }}</dt>
                                            @if ($difference->source === null && $difference->here === null)
                                                <dd>differs</dd>
                                            @else
                                                <dd>{{ $sourceName ?? 'The source' }}: @if ($momentOf($difference->source) !== null)<x-moment :at="$momentOf($difference->source)" />@else{{ $difference->source ?? '—' }}@endif. Here: @if ($momentOf($difference->here) !== null)<x-moment :at="$momentOf($difference->here)" />@else{{ $difference->here ?? '—' }}@endif.</dd>
                                            @endif
                                        @endforeach
                                    </dl>
                                @endif
                            </td>
                            <td>
                                @if ($record->settled || $record->linkable)
                                    @include('admin.imports.unplacedActions', ['run' => $run, 'record' => $record, 'cursor' => $cursor, 'refusal' => $refusedFor === $record->sourceReference ? $rowRefusal : null])
                                @elseif ($record->step === null)
                                    <span class="text-secondary">—</span>
                                @elseif ($record->stepAt === ImportStepPlace::Here && $stepPage !== null)
                                    <a href="{{ $stepPage }}" data-testid="unplacedStepHere">{{ $record->step }}</a>
                                @elseif ($record->stepAt === ImportStepPlace::Source && $record->sourceUrl !== null)
                                    <x-external-link :title="$record->step" :address="$record->sourceUrl" testid="unplacedStepAtSource" />
                                @else
                                    {{ $record->step }}
                                @endif
                            </td>
                            <td>
                                @if ($record->sourceUrl !== null)
                                    <x-external-link :title="$sourceName === null ? 'Open at the source' : 'Open in '.$sourceName" :address="$record->sourceUrl" testid="unplacedAtSource" />
                                @else
                                    <span class="text-secondary">—</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
                <x-pager :list="$unplacedPage" :target="\App\Http\Controllers\Admin\Imports\ShowImportRun::LIST" :first="$firstUnplaced" :previous="$previousUnplaced" :next="$nextUnplaced" label="Pages of the records that need a look" footer />
            @endif
        </x-record-section>
    </div>
</x-layouts.admin>
