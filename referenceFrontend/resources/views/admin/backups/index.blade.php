{{--
    The server and its backups (App\Http\Controllers\Admin\Backups\ShowBackups): first, in one line,
    whether the backups are up to date, which the API decides from its setting; then a card each, in
    columns that add themselves: whether the server answers as working, the last good backup of the
    database, the last whole backup of the stored files, and the last tested restore. Each card says what
    it shows when there is nothing yet.
--}}
@php
    $healthStatus = $health === null ? null : (is_string($health->status) ? $health->status : $health->status->value);
@endphp
<x-layouts.admin title="Status and backups">
    <x-page-header title="Status and backups" />

    @if ($backups === null)
        <x-refusal :refusal="$backupsRefusal" />
    @elseif ($backups->stale)
        <div class="alert alert-warning" role="status" data-testid="stale">The backup is out of date. There is no successful backup, or the last one is older than allowed.</div>
    @else
        <div class="alert alert-success" role="status" data-testid="fresh">The backup is up to date.</div>
    @endif

    <x-grid>
        <x-card title="The server" id="healthTitle" data-testid="health">
            @if ($health === null)
                <x-refusal :refusal="$healthRefusal" />
            @else
                <p class="mb-0">Right now it is
                    <span @class(['badge', 'bg-success-lt' => $healthStatus === 'ok', 'bg-danger-lt' => $healthStatus !== 'ok']) data-testid="healthStatus">{{ $healthStatus === 'ok' ? 'working' : 'not working' }}</span>
                </p>
            @endif
        </x-card>

        @if ($backups !== null)
            <x-card title="Database backup" id="backupsTitle" data-testid="backups">
                @if ($backups->lastGoodBackup === null)
                    <x-empty testid="noBackup">There has been no successful backup yet.</x-empty>
                @else
                    @include('admin.backups.made', ['made' => $backups->lastGoodBackup, 'when' => 'Last successful backup'])
                @endif
            </x-card>

            <x-card title="Stored files backup" id="filesTitle" data-testid="filesBackup">
                @if ($backups->lastWholeStoredFiles === null)
                    <x-empty testid="noFilesBackup">There has been no full backup of the stored files yet.</x-empty>
                @else
                    @include('admin.backups.made', ['made' => $backups->lastWholeStoredFiles, 'when' => 'Last full backup'])
                @endif
            </x-card>

            <x-card title="Restore test" id="restoreTitle" data-testid="restoreTest">
                @if ($backups->lastRestoreTest === null)
                    <x-empty testid="noRestoreTest">No restore test has been run.</x-empty>
                @else
                    @php $restoreOutcome = is_string($backups->lastRestoreTest->outcome) ? $backups->lastRestoreTest->outcome : $backups->lastRestoreTest->outcome->value; @endphp
                    <dl class="mb-0">
                        <dt>Finished</dt>
                        <dd><x-moment :at="$backups->lastRestoreTest->finishedAt" /></dd>
                        <dt>Result</dt>
                        <dd class="mb-0"><span @class(['badge', 'bg-success-lt' => $restoreOutcome === 'succeeded', 'bg-danger-lt' => $restoreOutcome !== 'succeeded']) data-testid="restoreOutcome">{{ $restoreOutcome === 'succeeded' ? 'Passed' : 'Failed' }}</span></dd>
                    </dl>
                @endif
            </x-card>
        @endif
    </x-grid>
</x-layouts.admin>
