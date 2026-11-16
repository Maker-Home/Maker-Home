{{--
    The admin home (App\Http\Controllers\Admin\Home\ShowHome): first what is waiting for the person, a
    tile for each queue given to a role they hold, with its count (QUE-1); then, in a grid of cards that
    adds columns as the screen widens, what needs attention and what is worth a glance. Each card is
    drawn only for a person the API says may read it, so a small role's home is short; a card's part is
    null for anyone else.

    $queues is null where the API refused: with $refusal, or without one where the refusal was that the
    person works no queue. A key the client does not know is shown without a link. $unset names the
    organization's details not yet set, each leading to its setting. $server, $plugins, $failedJobs,
    $overLimits, $quietKeys and $lastImport are App\Services\Admin\AdminDashboard's parts. No card shows
    a total that no operation gives. To a person who may place them, the last import's card says in one
    line how many records its source's last run left waiting for a person ($importWaiting, the source as
    the API answers it), and leads to the source's page.
--}}
@use('App\Support\Admin\Words')
@use('App\Support\Admin\IntegrationWords')
@use('App\Support\Admin\PluginPage')
@use('App\ApiClient\BackupOutcome')
@use('App\ApiClient\HealthStatus')
@use('App\ApiClient\JobQueueItemState')
@use('App\ApiClient\PluginState')
@use('App\ApiClient\QueueKey')
@use('App\ApiClient\Standing')
<x-layouts.admin title="Admin">
    <x-page-header title="Home">What is waiting for you, and what needs a look.</x-page-header>

    <section class="card mh-card mb-3" aria-labelledby="queuesTitle" data-testid="waitingForYou">
        <div class="card-header"><h2 class="card-title" id="queuesTitle">Waiting for you</h2></div>
        @if ($refusal !== null)
            <div class="card-body"><x-refusal :refusal="$refusal" /></div>
        @elseif ($queues === null)
            <x-empty testid="noQueues">No list that needs attention is given to a role you hold. The other admin screens are in the menu.</x-empty>
        @elseif ($queues->items === [] && $cursor === null)
            <x-empty testid="noQueues">No list that needs attention is given to a role you hold.</x-empty>
        @else
            <div class="card-body">
                <x-tiles label="Needs attention" data-testid="queues">
                    @foreach ($queues->items as $queue)
                        @php $key = $queue->key instanceof \BackedEnum ? (string) $queue->key->value : $queue->key; @endphp
                        @if ($queue->key instanceof QueueKey)
                            <x-tile :href="route('admin.queues.show', ['queueKey' => $key])" :label="Words::of($queue->key)" :figure="$queue->count" :attention="$queue->count > 0" :testid="'queue-'.$key" />
                        @else
                            <li class="mh-tiles__item" data-testid="queue-{{ $key }}">
                                <div class="mh-tile">
                                    <span class="mh-tile__label">{{ Words::of($queue->key) }}</span>
                                    <span class="mh-tile__figure" data-testid="count">{{ $queue->count }}</span>
                                    <span class="small text-secondary" data-testid="unknownQueue">This frontend needs updating to open it.</span>
                                </div>
                            </li>
                        @endif
                    @endforeach
                </x-tiles>
            </div>
            <x-admin.pager footer :first="$cursor !== null ? route('admin.home') : null" :next="$queues->nextCursor !== null ? route('admin.home', ['cursor' => $queues->nextCursor]) : null" label="Pages of the lists" />
        @endif
    </section>

    <x-grid data-testid="dashboard">
        @if ($canFindPeople)
            <x-card title="Find a person" id="findTitle" testid="findPerson">
                <form method="get" action="{{ route('admin.people.index') }}" class="d-flex gap-2" role="search">
                    <label class="visually-hidden" for="findPersonSearch">Name or email address</label>
                    <input type="search" class="form-control" id="findPersonSearch" name="search" placeholder="Name or email address" autocomplete="off">
                    <button type="submit" class="btn btn-primary">Find</button>
                </form>
            </x-card>
        @endif

        @if ($unset !== [])
            {{-- Drawn as <x-card> draws a card, with its title written as it is, apostrophe and all. --}}
            <section class="card mh-card" aria-labelledby="organizationTitle" data-testid="organizationUnset">
                <div class="card-header"><h2 class="card-title" id="organizationTitle">Set the organization's details</h2></div>
                <div class="card-body">
                    <p>Until these are set, times are shown and daily jobs run in the starting time zone, and the pages name no organization.</p>
                    <ul class="mb-0">
                        @foreach ($unset as $settingKey => $holds)
                            <li><a href="{{ route('admin.settings.show', ['settingKey' => $settingKey]) }}">{{ $holds }}</a></li>
                        @endforeach
                    </ul>
                </div>
            </section>
        @endif

        @if ($server !== null)
            <x-card title="The server and its backups" id="serverTitle" :href="route('admin.backups')" more="Backups" testid="serverAndBackups">
                <ul class="list-unstyled mb-0 d-grid gap-2">
                    <li data-testid="serverHealth">
                        @if ($server->health === null)
                            <x-refusal :refusal="$server->healthRefusal" />
                        @elseif ($server->health->status === HealthStatus::Ok)
                            <span class="badge bg-success-lt">Healthy</span> The server answers.
                        @else
                            <span class="badge bg-danger-lt">Failing</span> The server answers that it is failing.
                        @endif
                    </li>
                    @if ($server->backups === null)
                        <li><x-refusal :refusal="$server->backupsRefusal" /></li>
                    @else
                        <li data-testid="backupFreshness">
                            @if ($server->backups->stale)
                                <span class="badge bg-warning-lt">Stale</span> There is no good backup, or the last one is older than the setting allows.
                            @else
                                <span class="badge bg-success-lt">Up to date</span> The backup is up to date.
                            @endif
                        </li>
                        <li data-testid="lastGoodBackup">
                            @if ($server->backups->lastGoodBackup === null)
                                There has been no good backup.
                            @else
                                The last good backup: <x-moment :at="$server->backups->lastGoodBackup->finishedAt" />.
                            @endif
                        </li>
                        <li data-testid="lastRestoreTest">
                            @if ($server->backups->lastRestoreTest === null)
                                No restore has been tested.
                            @elseif ($server->backups->lastRestoreTest->outcome === BackupOutcome::Succeeded)
                                The last tested restore: <x-moment :at="$server->backups->lastRestoreTest->finishedAt" />. It held.
                            @else
                                The last tested restore: <x-moment :at="$server->backups->lastRestoreTest->finishedAt" />. <span class="text-danger">It failed.</span>
                            @endif
                        </li>
                    @endif
                </ul>
            </x-card>
        @endif

        @if ($plugins !== null)
            <x-card title="Plugins" id="pluginsTitle" :href="route('admin.plugins')" more="All plugins" :flush="$plugins->items !== []" testid="pluginFaults">
                @if ($plugins->refusal !== null)
                    <x-refusal :refusal="$plugins->refusal" />
                @elseif ($plugins->isEmpty())
                    <x-empty>{{ $plugins->more ? 'None of the first plugins listed has a recent fault.' : 'No plugin has a recent fault.' }}</x-empty>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($plugins->items as $plugin)
                            @php
                                $settings = PluginPage::settings($plugin);
                                $why = [];
                                if ($settings !== null && $settings->recentFaultCount > 0) {
                                    $why[] = $settings->recentFaultCount === 1 ? '1 recent fault' : $settings->recentFaultCount.' recent faults';
                                }
                                if ($settings !== null && $settings->state === PluginState::InUse && ! $settings->fits) {
                                    $why[] = lcfirst(IntegrationWords::notUsed($settings));
                                }
                            @endphp
                            <li class="list-group-item" data-testid="plugin-{{ $plugin->id }}">
                                <a href="{{ route('admin.plugins.show', ['pluginId' => $plugin->id]) }}">{{ $plugin->name }}</a>
                                <div class="small text-secondary">{{ ucfirst(implode('; ', $why)) }}</div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        @endif

        @if ($failedJobs !== null)
            <x-card title="Failed jobs" id="failedJobsTitle" :href="route('admin.jobs.queue', ['state' => JobQueueItemState::Failed->value])" more="All failed jobs" :flush="$failedJobs->items !== []" testid="failedJobs">
                @if ($failedJobs->refusal !== null)
                    <x-refusal :refusal="$failedJobs->refusal" />
                @elseif ($failedJobs->isEmpty())
                    <x-empty>No job has failed.</x-empty>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($failedJobs->items as $job)
                            <li class="list-group-item" data-testid="failedJob">
                                <span class="text-break">{{ $job->kind }}</span>
                                <div class="small text-secondary">{{ $job->attempts === 1 ? 'Tried once' : 'Tried '.$job->attempts.' times' }}; queued <x-moment :at="$job->createdAt" /></div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        @endif

        @if ($overLimits !== null)
            <x-card title="Over a limit now" id="overLimitsTitle" :href="route('admin.limits.index')" more="Rate limits" :flush="$overLimits->items !== []" testid="overLimits">
                @if ($overLimits->refusal !== null)
                    <x-refusal :refusal="$overLimits->refusal" />
                @elseif ($overLimits->isEmpty())
                    <x-empty>Nobody is over a limit now.</x-empty>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($overLimits->items as $hit)
                            <li class="list-group-item" data-testid="overLimit">
                                <code class="text-break">{{ $hit->subject }}</code>
                                <div class="small text-secondary">The limit {{ $hit->rateLimitClass }}, counted by {{ mb_strtolower(Words::of($hit->countedBy)) }}; it may call again in {{ $hit->waitSeconds === 1 ? '1 second' : $hit->waitSeconds.' seconds' }}</div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        @endif

        @if ($quietKeys !== null)
            <x-card title="Keys gone quiet" id="quietKeysTitle" :href="route('admin.keys.index', ['quiet' => 'yes'])" more="All quiet keys" :flush="$quietKeys->items !== []" testid="quietKeys">
                @if ($quietKeys->refusal !== null)
                    <x-refusal :refusal="$quietKeys->refusal" />
                @elseif ($quietKeys->isEmpty())
                    <x-empty>Every key that should call is calling.</x-empty>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($quietKeys->items as $integrationKey)
                            <li class="list-group-item" data-testid="quietKey">
                                <a href="{{ route('admin.keys.show', ['integrationKeyId' => $integrationKey->id]) }}">{{ $integrationKey->name }}</a>
                                <div class="small text-secondary">
                                    @if ($integrationKey->lastCalledAt === null)
                                        It has never called.
                                    @else
                                        It last called <x-moment :at="$integrationKey->lastCalledAt" />.
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-card>
        @endif

        @if ($lastImport !== null)
            @php $run = $lastImport->items[0] ?? null; @endphp
            @php $waiting = $importWaiting === null ? 0 : (PluginPage::importRuns($importWaiting)->waitingForAPerson ?? 0); @endphp
            <x-card title="The last import" id="lastImportTitle" :href="$run !== null ? route('admin.plugins.runs.show', ['pluginId' => $run->pluginId, 'importRunId' => $run->id]) : route('admin.plugins')" :more="$run !== null ? 'See the run' : 'Plugins'" testid="lastImport">
                @if ($lastImport->refusal !== null)
                    <x-refusal :refusal="$lastImport->refusal" />
                @elseif ($run === null)
                    <x-empty>No import has run.</x-empty>
                @else
                    <dl class="mb-0">
                        <dt>Where it stands</dt>
                        <dd><span class="badge {{ IntegrationWords::stateBadge($run->state) }}" data-testid="importState">{{ IntegrationWords::importState($run->state) }}</span>@if ($run->dryRun) <span class="badge bg-secondary-lt">A trial run</span>@endif</dd>
                        @if ($run->failure !== null)
                            <dd class="text-danger" data-testid="importFailure">{{ $run->failure }}</dd>
                        @endif
                        <dt>Ended</dt>
                        <dd><x-moment :at="$run->finishedAt" /></dd>
                        <dt>Records it could not place</dt>
                        <dd class="mb-0" data-testid="importUnplaced">{{ $run->unplacedCount }}</dd>
                    </dl>
                    @if ($importWaiting !== null && $waiting > 0)
                        <p class="mt-3 mb-0" data-testid="importWaiting">{{ $waiting === 1 ? '1 record' : $waiting.' records' }} from {{ $importWaiting->name }} {{ $waiting === 1 ? 'waits' : 'wait' }} for a person to place. <a href="{{ route('admin.plugins.show', ['pluginId' => $importWaiting->id]) }}">Place them</a></p>
                    @endif
                @endif
            </x-card>
        @endif

        @if ($canListMemberships)
            <x-card title="Memberships" id="membershipsTitle" :href="route('admin.people.index')" more="All people" testid="membershipsByStanding">
                <p class="text-secondary">The memberships that may need a word, by where they stand.</p>
                <x-chips label="Memberships by standing" :chips="[
                    ['label' => 'Pending', 'href' => route('admin.people.index', ['standing' => Standing::Pending->value]), 'current' => false],
                    ['label' => 'In grace', 'href' => route('admin.people.index', ['standing' => Standing::Grace->value]), 'current' => false],
                    ['label' => 'Lapsed', 'href' => route('admin.people.index', ['standing' => Standing::Lapsed->value]), 'current' => false],
                ]" />
            </x-card>
        @endif
    </x-grid>
</x-layouts.admin>
