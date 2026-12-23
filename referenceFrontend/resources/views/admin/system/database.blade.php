{{--
    The Database card of the System status page, for a system admin (ADM-17): whether the database is up
    to date with the code, each migration that waits, the newest upgrade, how the deferred steps stand and
    the free disk on the database host, from readSystemStatus's database ($database, null where the read
    was refused, with $statusRefusal drawn in its place).
--}}
@php
    use App\Support\Admin\SystemWords;
@endphp
<x-card title="Database" id="databaseTitle" part="{{ \App\Http\Controllers\Admin\System\ShowSystemStatus::DATABASE }}" testid="database">
    @if ($database === null)
        <x-refusal :refusal="$statusRefusal" />
    @else
        @if ($database->upToDate)
            <p data-testid="databaseState">Up to date. {{ SystemWords::count($database->appliedCount, 'migration', 'migrations') }} applied.</p>
        @else
            <p class="mb-2" data-testid="databaseState">{{ SystemWords::count($database->waitingCount, 'migration', 'migrations') }} waiting. The database is behind the code.</p>
            <ul class="mb-2" data-testid="waitingMigrations">
                @foreach ($database->waiting as $name)
                    <li><code>{{ $name }}</code></li>
                @endforeach
            </ul>
            <p>A waiting migration is applied on the server by mh update, which takes a backup first. This page applies nothing.</p>
        @endif
        @if ($database->lastUpgrade !== null)
            <p data-testid="lastUpgrade">Last upgrade: {{ $database->lastUpgrade }}</p>
        @endif
        <div class="mb-3" data-testid="deferredSteps">
            @if ($database->stepsRunning !== [])
                <p class="mb-1" data-testid="stepsRunning">Running now: {{ implode(', ', $database->stepsRunning) }}.</p>
            @endif
            @if ($database->stepsFailed !== [])
                <p class="mb-1" data-testid="stepsFailed">Failed: {{ SystemWords::count(count($database->stepsFailed), 'migration', 'migrations') }}. Fix the cause, then press Try again on the migration below.</p>
            @endif
            @if ($database->stepsWaiting !== [])
                <p class="mb-1" data-testid="stepsWaiting">Waiting to run: {{ SystemWords::count(count($database->stepsWaiting), 'migration', 'migrations') }}.</p>
            @endif
            @if ($database->stepsRunning === [] && $database->stepsFailed === [] && $database->stepsWaiting === [])
                <p class="mb-1" data-testid="stepsDone">Every deferred step has run.</p>
            @endif
        </div>
        @if ($database->freeDiskBytes !== null)
            <p class="mb-0" data-testid="freeDisk">Free disk on the database host: {{ SystemWords::size($database->freeDiskBytes) }}, of which {{ SystemWords::size($database->diskMarginBytes) }} is kept free.</p>
        @else
            <p class="mb-0" data-testid="freeDisk">The free disk on the database host can't be read, so deferred steps will not run. mh db disk-probe prints the statements that let the server read it.</p>
        @endif
    @endif
</x-card>
