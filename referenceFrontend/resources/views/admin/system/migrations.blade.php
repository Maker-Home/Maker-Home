{{--
    The Migrations card of the System status page: the list's bar (<x-list-bar>, $bar), drawn from what
    the list declares (App\Http\Controllers\Admin\System\MigrationList): Views, with a built-in view for
    each status and one for Steps failed; then one form with Status and Deferred steps, sent by its one
    Apply; then Clear all. Under it the results (<x-list-bar.results>): $migrations is a page of
    listMigrations, newest first, null where the API refused, with $listRefusal then; $cursor is the page's
    cursor and $kept the address's filters, for the pager and for Try again.

    Each migration by its name, with "Its file is not in this code." where the code no longer holds it; its
    status; the upgrade that applied it; when it applied, as every page draws a moment, or "Not recorded"
    where it applied before that was kept, and a dash while it waits; and how its deferred steps stand. A migration with deferred steps
    is followed by a row across the table that holds them, with the cleanup last. Try again is offered on
    a migration whose deferred steps failed, and on no other: drawn disabled, with the kit's sentence,
    where the person may not schedule a job. Its refusal ($rowRefusal, for $refusedFor) is
    drawn in a row under that migration.
--}}
@php
    use App\Support\Admin\Lists\ListDeclaration;
    use App\Support\Admin\SystemWords;

    $rows = $migrations !== null ? $migrations->items : [];
    $carried = [...$kept, ...($cursor === null ? [] : [ListDeclaration::CURSOR => $cursor]), ...($view === null ? [] : [ListDeclaration::VIEW => $view])];
@endphp
<x-list-bar :bar="$bar" label="Migrations" class="mb-3 mt-3" />
<x-list-bar.results>
    <x-card title="Migrations" id="migrationsTitle" testid="migrations" flush>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($rows === [])
            <x-empty testid="noMigrations">No migrations found.</x-empty>
        @else
            <x-table label="The migrations" :headings="['Migration', 'Status', 'Upgrade', 'Applied', 'Deferred steps', 'Actions']" actions>
                @foreach ($rows as $migration)
                    @php
                        $state = is_string($migration->state) ? $migration->state : $migration->state->value;
                        $stepsState = $migration->stepsState === null ? null : (is_string($migration->stepsState) ? $migration->stepsState : $migration->stepsState->value);
                    @endphp
                    <tr data-testid="migration" data-name="{{ $migration->name }}">
                        <td>
                            <code>{{ $migration->name }}</code>
                            @if (! $migration->inCode)
                                <div class="text-secondary small" data-testid="notInCode">Its file is not in this code.</div>
                            @endif
                        </td>
                        <td><span class="badge {{ SystemWords::badge($state) }}">{{ SystemWords::migrationState($migration->state) }}</span></td>
                        <td>{{ $migration->upgrade ?? '—' }}</td>
                        <td data-testid="appliedAt">
                            @if ($migration->appliedAt !== null)
                                <x-moment :at="$migration->appliedAt" />
                            @elseif ($state === 'applied')
                                <span class="text-secondary">Not recorded</span>
                            @else
                                <span class="text-secondary">—</span>
                            @endif
                        </td>
                        <td>
                            @if ($migration->stepsState === null)
                                <span class="text-secondary">—</span>
                            @else
                                <span class="badge {{ SystemWords::badge($stepsState) }}" data-testid="stepsState">{{ SystemWords::stepsState($migration->stepsState) }}</span>
                            @endif
                        </td>
                        <td>
                            @if ($stepsState === 'failed')
                                <x-permitted-action operation="scheduleJob" label="Try again" :testid="'retry-'.$migration->name" small>
                                    <form method="post" action="{{ route('admin.system.retry', ['migration' => $migration->name]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\System\ShowSystemStatus::RETRY_TARGET }}">
                                        @csrf
                                        @foreach ($carried as $field => $value)
                                            <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                        @endforeach
                                        <button type="submit" class="btn btn-outline-primary btn-sm" data-testid="retry-{{ $migration->name }}">Try again<span class="visually-hidden">: {{ $migration->name }}</span></button>
                                    </form>
                                </x-permitted-action>
                            @endif
                        </td>
                    </tr>
                    @if ($refusedFor === $migration->name && $rowRefusal !== null)
                        <tr data-testid="retryRefused">
                            <td colspan="6" data-label="Try again"><x-refusal :refusal="$rowRefusal" /></td>
                        </tr>
                    @endif
                    @if ($migration->steps !== [])
                        <tr data-testid="steps" data-name="{{ $migration->name }}">
                            <td colspan="6" data-label="Deferred steps">
                                <x-table :label="'The deferred steps of '.$migration->name" :headings="['Step', 'What it does', 'Status', 'Attempts', 'Started', 'Ended', 'Error']" :card="false" class="mb-0">
                                    @foreach ($migration->steps as $step)
                                        @php($stepState = is_string($step->state) ? $step->state : $step->state->value)
                                        <tr data-testid="step">
                                            <td>{{ $step->position === null || (is_string($step->type) ? $step->type : $step->type->value) === 'cleanup' ? 'Cleanup' : $step->position }}</td>
                                            <td>{{ $step->description }}</td>
                                            <td><span class="badge {{ SystemWords::badge($stepState) }}">{{ SystemWords::stepState($step->state) }}</span></td>
                                            <td>{{ $step->attempts }}</td>
                                            <td><x-moment :at="$step->startedAt" /></td>
                                            <td><x-moment :at="$step->endedAt" /></td>
                                            <td>{{ $step->error ?? '—' }}</td>
                                        </tr>
                                    @endforeach
                                </x-table>
                            </td>
                        </tr>
                    @endif
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$migrations" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.system', $kept) : null"
                       :previous="$migrations !== null && $migrations->previousCursor !== null ? route('admin.system', [...$kept, 'cursor' => $migrations->previousCursor]) : null"
                       :next="$migrations !== null && $migrations->nextCursor !== null ? route('admin.system', [...$kept, 'cursor' => $migrations->nextCursor]) : null" label="Pages of the migrations" />
    </x-card>
</x-list-bar.results>
