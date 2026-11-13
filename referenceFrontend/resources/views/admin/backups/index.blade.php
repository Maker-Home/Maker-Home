{{--
    The system's status and the state of the backups (App\Http\Controllers\Admin\Backups\ShowBackups):
    whether the server answers as healthy, the last good backup, the last tested restore and whether the
    backup is stale.
--}}
<x-layouts.admin title="Backups">
    <div class="page-header d-print-none">
        <h1 class="page-title">Status and backups</h1>
    </div>
    <div class="row row-cards">
        <div class="col-12 col-lg-4">
            <section class="card" aria-labelledby="healthTitle" data-testid="health">
                <div class="card-header"><h2 class="card-title" id="healthTitle">The system</h2></div>
                <div class="card-body">
                    @if ($health === null)
                        <x-refusal :refusal="$healthRefusal" />
                    @else
                        @php $healthStatus = is_string($health->status) ? $health->status : $health->status->value; @endphp
                        <p class="mb-0">The server answers:
                            <span @class(['badge', 'bg-success-lt' => $healthStatus === 'ok', 'bg-danger-lt' => $healthStatus !== 'ok']) data-testid="healthStatus">{{ $healthStatus === 'ok' ? 'healthy' : 'failing' }}</span>
                        </p>
                    @endif
                </div>
            </section>
        </div>
        <div class="col-12 col-lg-8">
            <section class="card" aria-labelledby="backupsTitle" data-testid="backups">
                <div class="card-header"><h2 class="card-title" id="backupsTitle">Backups</h2></div>
                <div class="card-body">
                    @if ($backups === null)
                        <x-refusal :refusal="$backupsRefusal" />
                    @else
                        @if ($backups->stale)
                            <div class="alert alert-warning" role="status" data-testid="stale">The backup is stale: there is no good backup, or the last one is older than the setting allows.</div>
                        @else
                            <div class="alert alert-success" role="status" data-testid="fresh">The backup is up to date.</div>
                        @endif
                        <h3 class="h4">The last good backup</h3>
                        @if ($backups->lastGoodBackup === null)
                            <p class="text-secondary">There has been no good backup.</p>
                        @else
                            <dl class="row">
                                <dt class="col-sm-4">Made and sent</dt>
                                <dd class="col-sm-8"><x-moment :at="$backups->lastGoodBackup->finishedAt" :zone="$zone" /></dd>
                                <dt class="col-sm-4">Size, encrypted</dt>
                                <dd class="col-sm-8">{{ number_format($backups->lastGoodBackup->sizeBytes) }} bytes</dd>
                                <dt class="col-sm-4">Destination</dt>
                                <dd class="col-sm-8">{{ $backups->lastGoodBackup->destination }}</dd>
                                <dt class="col-sm-4">Kept at</dt>
                                <dd class="col-sm-8">{{ $backups->lastGoodBackup->location }}</dd>
                            </dl>
                        @endif
                        <h3 class="h4">The last tested restore</h3>
                        @if ($backups->lastRestoreTest === null)
                            <p class="mb-0 text-secondary">No restore has been tested.</p>
                        @else
                            @php $restoreOutcome = is_string($backups->lastRestoreTest->outcome) ? $backups->lastRestoreTest->outcome : $backups->lastRestoreTest->outcome->value; @endphp
                            <dl class="row mb-0">
                                <dt class="col-sm-4">Ended</dt>
                                <dd class="col-sm-8"><x-moment :at="$backups->lastRestoreTest->finishedAt" :zone="$zone" /></dd>
                                <dt class="col-sm-4">Outcome</dt>
                                <dd class="col-sm-8 mb-0"><span @class(['badge', 'bg-success-lt' => $restoreOutcome === 'succeeded', 'bg-danger-lt' => $restoreOutcome !== 'succeeded']) data-testid="restoreOutcome">{{ $restoreOutcome === 'succeeded' ? 'It held, and every check passed' : 'It failed' }}</span></dd>
                            </dl>
                        @endif
                    @endif
                </div>
            </section>
        </div>
    </div>
</x-layouts.admin>
