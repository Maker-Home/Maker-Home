{{--
    An import source's section of its plugin's page, after the form (App\Http\Controllers\Admin\Plugins\ShowPlugin): its
    runs, each with what it did or would do and why it failed, each leading to the run's page with the
    address of these runs as filtered ($runsFrom, App\Http\Controllers\Admin\Plugins\PluginImportRunList), so
    the run steps through them, filtered by status and by type with plain choices that
    are links, which redraw the choices, #runChips, and the lists of the page, the problems and the runs,
    in place, as the runs' pager does, and the form that starts a full dry run of this source, its submit drawn disabled, with the
    kit's sentence, where the API says the person may not start a run. A real run is started from a finished dry run's page, behind a confirm; one person is brought
    up to date from their own page. Start a dry run goes on to the run's page, so its form is a page of
    its own (data-mh-page), and it carries the idempotency key the page drew ($startRunKey), so a second
    press is answered with the run the first started. On a phone the table stacks.
--}}
@php
    use App\ApiClient\ImportRunState;
    use App\ApiClient\ImportRunType;
    use App\Http\Controllers\Admin\Imports\ShowImportRun;
    use App\Support\Admin\IntegrationWords;
    $typeKept = array_filter(['type' => $runType?->value]);
    $stateKept = array_filter(['runState' => $runState?->value]);
    $stateChips = [['label' => 'All', 'href' => route('admin.plugins.show', ['pluginId' => $plugin->id, ...$typeKept, ...$kept]), 'current' => $runState === null]];
    foreach (ImportRunState::cases() as $case) {
        $stateChips[] = ['label' => IntegrationWords::importState($case), 'href' => route('admin.plugins.show', ['pluginId' => $plugin->id, 'runState' => $case->value, ...$typeKept, ...$kept]), 'current' => $runState === $case];
    }
    $typeChips = [['label' => 'All types', 'href' => route('admin.plugins.show', ['pluginId' => $plugin->id, ...$stateKept, ...$kept]), 'current' => $runType === null]];
    foreach (ImportRunType::cases() as $case) {
        $typeChips[] = ['label' => IntegrationWords::importRunType($case), 'href' => route('admin.plugins.show', ['pluginId' => $plugin->id, ...$stateKept, 'type' => $case->value, ...$kept]), 'current' => $runType === $case];
    }
@endphp
<x-record-section id="pluginImportRuns" title="Import runs" testid="sectionImportRuns">
<section class="card mb-3" aria-labelledby="startTitle">
    <div class="card-header"><h3 class="card-title" id="startTitle">Start a dry run</h3></div>
    <div class="card-body">
        <form method="post" action="{{ route('admin.plugins.runs.start', ['pluginId' => $plugin->id]) }}" data-mh-page data-testid="startForm" novalidate>
            @csrf
            <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $startRunKey }}">
            @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Imports\StartImportRun::FORM, 'faults' => $formFaults])
            <p class="form-hint">A dry run changes nothing. It shows what a real run would do. Start the real run from the finished dry run's page, once you have checked its numbers.</p>
            <x-permitted-action operation="startImportRun" :when="$importRuns->mayStartRuns" label="Start a dry run" testid="startRun">
                <x-button variant="primary" testid="startRun">Start a dry run</x-button>
            </x-permitted-action>
        </form>
    </div>
</section>

<div class="d-flex flex-column gap-2 mb-3" data-testid="runFilters">
    <x-chips id="runChips" data-mh-part label="Show runs by status" :chips="$stateChips" target="runChips runTypeChips faultsList runsList" />
    <x-chips id="runTypeChips" data-mh-part label="Show runs by type" :chips="$typeChips" target="runChips runTypeChips faultsList runsList" />
</div>

<section id="runsList" data-mh-part class="card mb-3" aria-labelledby="runsTitle">
    <div class="card-header"><h3 class="card-title" id="runsTitle">Runs</h3></div>
    @if ($runsRefusal !== null)
        <div class="card-body"><x-refusal :refusal="$runsRefusal" /></div>
    @elseif ($runs === [])
        <div class="card-body">
            <x-empty testid="noRuns">
                {{ $runState !== null || $runType !== null ? 'No results.' : 'No import has run yet.' }}
                @if ($runState !== null || $runType !== null)
                    <x-slot:action><x-button :href="route('admin.plugins.show', ['pluginId' => $plugin->id, ...$kept])" target="runChips runTypeChips faultsList runsList">Show all</x-button></x-slot:action>
                @endif
            </x-empty>
        </div>
    @else
        <x-table label="The runs" :headings="['Started', 'Type', 'Status', 'Finished', 'What it did', 'Not matched']" data-testid="runs">
            @foreach ($runs as $run)
                <tr data-testid="run">
                    <td><a href="{{ route('admin.plugins.runs.show', ['pluginId' => $plugin->id, 'importRunId' => $run->id, ...$runsFrom]) }}">@if ($run->startedAt !== null)<x-moment :at="$run->startedAt" />@else Not started yet @endif</a></td>
                    <td>{{ IntegrationWords::importRunType($run->type) }}{{ $run->dryRun ? ', dry run' : '' }}{{ $run->personId !== null ? ', one person' : '' }}</td>
                    <td><x-status :tone="IntegrationWords::stateTone($run->state)">{{ IntegrationWords::importState($run->state) }}</x-status>@if ($run->failure !== null)<div class="text-danger" data-testid="runFailure">{{ $run->failure }}</div>@endif</td>
                    <td><x-moment :at="$run->finishedAt" /></td>
                    <td data-testid="runCounts">{{ ShowImportRun::whatItDid($run) }}</td>
                    <td>{{ $run->unplacedCount }}</td>
                </tr>
            @endforeach
        </x-table>
    @endif
    <x-admin.pager :list="$runsPage" target="faultsList runsList" :first="$firstRuns" :previous="$previousRuns" :next="$nextRuns" label="Pages of the runs" footer />
</section>
</x-record-section>
