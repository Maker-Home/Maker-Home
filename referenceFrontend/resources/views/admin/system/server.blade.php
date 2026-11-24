{{--
    The Server card of the System status page, the part systemServer: one fact each, with its label, its
    line and a link to the page that shows more. Version, the scheduled jobs and the background tasks come
    from readSystemStatus ($status, null where it was refused, with $statusRefusal in their place), the
    search engine from readSearchState ($search) and the backups from readBackupStatus ($backups), each
    read only for a person who may make that read, and the plugins from the status's
    `plugins`, which the API leaves out for a person who may not see the plugins. Where the person may not
    see a line, its value is left out and its link drawn disabled with the kit's sentence. A refusal of the
    search or the backups is said on its line. $reads marks the card to read itself again, alone.
--}}
@php
    use App\Http\Controllers\Admin\System\ShowSystemStatus;
    use App\Support\Admin\SystemWords;

    $differ = $search === null ? 0 : count(array_filter($search->groups, static fn (\App\ApiClient\SearchGroupState $group): bool => $group->documents !== null && $group->documents !== $group->records));
    $restoreOutcome = $backups?->lastRestoreTest === null ? null : (is_string($backups->lastRestoreTest->outcome) ? $backups->lastRestoreTest->outcome : $backups->lastRestoreTest->outcome->value);
@endphp
<x-card title="Server" id="serverTitle" part="{{ \App\Http\Controllers\Admin\System\ShowSystemStatus::SERVER }}" testid="server" :data-mh-read-again="$reads ? ShowSystemStatus::SERVER_SECONDS : null">
    @if ($status === null)
        <x-refusal :refusal="$statusRefusal" />
    @else
        <dl class="row mb-0">
            <dt class="col-sm-4">Version</dt>
            <dd class="col-sm-8" data-testid="version">
                @if ($status->version !== null)
                    <code title="{{ $status->version }}">{{ substr($status->version, 0, 12) }}</code>
                @else
                    Unknown
                @endif
            </dd>

            <dt class="col-sm-4">Scheduled jobs</dt>
            <dd class="col-sm-8">
                <p class="mb-1" data-testid="scheduler">
                    @if ($status->scheduler->lastRunStartedAt === null)
                        No run yet.
                    @elseif ($status->scheduler->stopped)
                        Stopped. No run has started since <x-moment :at="$status->scheduler->lastRunStartedAt" />.
                    @else
                        Running. The last run started <x-moment :at="$status->scheduler->lastRunStartedAt" />.
                    @endif
                    @if ($status->scheduler->failedRunCount > 0)
                        {{ SystemWords::count($status->scheduler->failedRunCount, 'run', 'runs') }} failed in the last day.
                    @endif
                </p>
                <a href="{{ route('admin.jobs.runs', $status->scheduler->failedRunCount > 0 ? ['state' => 'failed'] : []) }}" data-testid="jobsLink">Jobs</a>
            </dd>

            <dt class="col-sm-4">Background tasks</dt>
            <dd class="col-sm-8">
                <p class="mb-1" data-testid="jobQueue">
                    @if ($status->jobQueue->stuck)
                        Stuck. A task has waited since <x-moment :at="$status->jobQueue->oldestWaitingSince" /> and no worker has taken it.
                    @else
                        {{ number_format($status->jobQueue->waitingCount) }} waiting, {{ number_format($status->jobQueue->failedCount) }} failed.
                    @endif
                </p>
                <a href="{{ route('admin.jobs.queue', $status->jobQueue->failedCount > 0 ? ['state' => 'failed'] : []) }}" data-testid="queueLink">Background tasks</a>
            </dd>

            <dt class="col-sm-4">Search</dt>
            <dd class="col-sm-8">
                @if ($searchRefusal !== null)
                    <p class="mb-1" data-testid="search">{{ $searchRefusal->message }}</p>
                @elseif ($search !== null)
                    <p class="mb-1" data-testid="search">
                        @if (! $search->setUp)
                            Not set up.
                        @elseif (! $search->working)
                            Not working. The search engine does not answer.
                        @else
                            Working.
                        @endif
                        @if ($search->rebuilding)
                            Being brought up to date now.
                        @endif
                        @if ($differ > 0)
                            {{ $differ === 1 ? '1 group differs from the records.' : number_format($differ).' groups differ from the records.' }}
                        @endif
                    </p>
                @endif
                <x-permitted-action operation="readSearchState" label="Search" testid="searchLink" small>
                    <a href="{{ route('admin.searchEngine') }}" data-testid="searchLink">Search</a>
                </x-permitted-action>
            </dd>

            <dt class="col-sm-4">Backups</dt>
            <dd class="col-sm-8">
                @if ($backupsRefusal !== null)
                    <p class="mb-1" data-testid="backups">{{ $backupsRefusal->message }}</p>
                @elseif ($backups !== null)
                    <p class="mb-1" data-testid="backups">
                        @if ($backups->lastGoodBackup !== null)
                            Last good backup <x-moment :at="$backups->lastGoodBackup->finishedAt" />.
                        @else
                            No good backup yet.
                        @endif
                        @if ($backups->stale)
                            <span class="badge bg-warning-lt" data-testid="backupsStale">Stale.</span>
                        @endif
                        @if ($backups->lastRestoreTest !== null)
                            Last restore test <x-moment :at="$backups->lastRestoreTest->finishedAt" />: {{ $restoreOutcome === 'succeeded' ? 'passed' : 'failed' }}.
                        @else
                            No restore test yet.
                        @endif
                    </p>
                @endif
                <x-permitted-action operation="readBackupStatus" label="Backups" testid="backupsLink" small>
                    <a href="{{ route('admin.backups') }}" data-testid="backupsLink">Backups</a>
                </x-permitted-action>
            </dd>

            <dt class="col-sm-4">Plugins</dt>
            <dd class="col-sm-8 mb-0">
                @if ($status->plugins !== null)
                    <p class="mb-1" data-testid="plugins">
                        @if ($status->plugins->waitingCount === 0)
                            Every plugin in use is working.
                        @else
                            {{ SystemWords::count($status->plugins->waitingCount, 'plugin in use is', 'plugins in use are') }} not being used.
                        @endif
                        @if ($status->plugins->settingsWaitingCount > 0)
                            {{ SystemWords::count($status->plugins->settingsWaitingCount, 'setting names', 'settings name') }} a plugin that is not in use.
                        @endif
                    </p>
                @endif
                <x-permitted-action operation="listPlugins" :when="$status->plugins !== null" label="Plugins" testid="pluginsLink" small>
                    <a href="{{ route('admin.plugins') }}" data-testid="pluginsLink">Plugins</a>
                </x-permitted-action>
            </dd>
        </dl>
    @endif
</x-card>
