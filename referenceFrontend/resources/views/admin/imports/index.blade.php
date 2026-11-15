{{--
    The import runs (App\Http\Controllers\Admin\Imports\ShowImportRuns), each with what it did or would
    do and why it failed, filtered by status and by import plugin with plain choices that are links, and,
    for a person who may run imports, the form that starts a dry run, the plugin chosen from plain
    choices. A real run is started from a finished dry run's page, behind a confirm; one person is
    brought up to date from their own page. On a phone the table stacks.
--}}
@php
    use App\ApiClient\ImportRunState;
    use App\Http\Controllers\Admin\Imports\ShowImportRun;
    use App\Support\Admin\IntegrationWords;
    $sourceAtFault = $refusal !== null && $refusal->concerns('pluginId');
    $filtered = $pluginId !== null || $state !== null;
    $kept = array_filter(['pluginId' => $pluginId]);
    $stateChips = [['label' => 'All', 'href' => route('admin.imports', $kept), 'current' => $state === null]];
    foreach (ImportRunState::cases() as $case) {
        $stateChips[] = ['label' => IntegrationWords::importState($case), 'href' => route('admin.imports', [...$kept, 'state' => $case->value]), 'current' => $state === $case];
    }
    $sourceChips = null;
    if ($sources !== null && count($sources) > 1) {
        $keptState = array_filter(['state' => $state?->value]);
        $sourceChips = [['label' => 'From anywhere', 'href' => route('admin.imports', $keptState), 'current' => $pluginId === null]];
        foreach ($sources as $source) {
            $sourceChips[] = ['label' => $source->name, 'href' => route('admin.imports', [...$keptState, 'pluginId' => $source->id]), 'current' => $pluginId === $source->id];
        }
    }
    $sourceChoices = [];
    foreach ($sources ?? [] as $source) {
        $sourceChoices[$source->id] = $source->name.' ('.mb_strtolower(IntegrationWords::pluginState($source->state)).')';
    }
    $chosenSource = is_string(old('pluginId')) ? old('pluginId') : (count($sourceChoices) === 1 ? array_key_first($sourceChoices) : null);
@endphp
<x-layouts.admin title="Imports">
    <x-page-header title="Imports">An import reads the system you are moving from and brings in what changed. Each run ends by comparing the two.</x-page-header>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    @if ($mayRun)
        <section class="card mb-3" aria-labelledby="startTitle">
            <div class="card-header"><h2 class="card-title" id="startTitle">Start a dry run</h2></div>
            <div class="card-body">
                @if ($sources === null)
                    <x-empty testid="noSources">Your role cannot see the plugins, so there is nothing to import from here.</x-empty>
                @elseif ($sources === [])
                    <x-empty testid="noSources">No import plugin is installed.</x-empty>
                @else
                    <form method="post" action="{{ route('admin.imports.start') }}" data-testid="startForm" novalidate>
                        @csrf
                        <x-choices name="pluginId" id="startSource" label="Import from" :choices="$sourceChoices" :value="$chosenSource" class="mb-2" />
                        @if ($sourceAtFault)
                            <div class="invalid-feedback d-block mb-2" id="startSourceError">{{ $refusal->fields['pluginId'] }}</div>
                        @endif
                        <p class="form-hint">A dry run changes nothing. It shows what a real run would do. Start the real run from the finished dry run's page, once you have checked its numbers.</p>
                        <button type="submit" class="btn btn-primary">Start a dry run</button>
                    </form>
                @endif
            </div>
        </section>
    @endif

    <div class="d-flex flex-column gap-2 mb-3" data-testid="runFilters">
        <x-chips label="Show runs by status" :chips="$stateChips" />
        @if ($sourceChips !== null)
            <x-chips label="Show runs by import plugin" :chips="$sourceChips" />
        @endif
    </div>

    <section class="card" aria-labelledby="runsTitle">
        <div class="card-header"><h2 class="card-title" id="runsTitle">Runs</h2></div>
        @if ($runs === [])
            <div class="card-body">
                <x-empty testid="noRuns">
                    {{ $filtered ? 'No runs match.' : 'No import has run yet.' }}
                    @if ($filtered)
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.imports') }}">Show all</a></x-slot:action>
                    @endif
                </x-empty>
            </div>
        @else
            <x-table label="The runs" :headings="['Started', 'Kind', 'Status', 'Finished', 'What it did', 'Not matched']" data-testid="runs">
                @foreach ($runs as $run)
                    <tr data-testid="run">
                        <td><a href="{{ route('admin.imports.show', ['importRunId' => $run->id]) }}">@if ($run->startedAt !== null)<x-moment :at="$run->startedAt" />@else Not started yet @endif</a></td>
                        <td>{{ $run->dryRun ? 'Dry run' : 'Real run' }}{{ $run->personId !== null ? ', one person' : '' }}</td>
                        <td><span class="badge {{ IntegrationWords::stateBadge($run->state) }}">{{ IntegrationWords::importState($run->state) }}</span>@if ($run->failure !== null)<div class="text-danger" data-testid="runFailure">{{ $run->failure }}</div>@endif</td>
                        <td><x-moment :at="$run->finishedAt" /></td>
                        <td data-testid="runCounts">{{ ShowImportRun::whatItDid($run) }}</td>
                        <td>{{ $run->unplacedCount }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :first="$firstPage" :next="$nextPage" label="Pages of the runs" footer />
    </section>
</x-layouts.admin>
