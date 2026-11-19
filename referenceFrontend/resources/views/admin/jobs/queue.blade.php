{{--
    The background tasks (App\Http\Controllers\Admin\Jobs\ListJobQueueItems): the work the system does in
    the background, filtered by status with plain choices that are links, and by the type of task with
    one field. Each task is shown by its type in words. A failed task can be tried again, drawn disabled,
    with the kit's sentence, where $mayRetry says the person lacks the permission, and See the log leads
    to its lines in the system log.
--}}
@php
    $stateNow = $filters['state'] ?? '';
    $stateWords = ['' => 'All', 'waiting' => 'Waiting', 'running' => 'Running', 'done' => 'Done', 'failed' => 'Failed'];
    $chips = [];
    foreach ($stateWords as $stateValue => $stateLabel) {
        $chips[] = ['label' => $stateLabel, 'href' => route('admin.jobs.queue', array_filter([...$filters, 'state' => $stateValue], static fn (string $given): bool => $given !== '')), 'current' => $stateNow === $stateValue];
    }
@endphp
<x-layouts.admin title="Background tasks">
    <x-page-header title="Background tasks">Work the system does in the background, such as sending an email or a webhook. A task that failed stays here until you try it again.</x-page-header>
    @include('admin.jobs.tabs')
    <x-admin-notices :done="$done" :refusal="$refusal" />
    <x-chips label="Which tasks" :chips="$chips" class="mb-3" />
    <x-filters :action="route('admin.jobs.queue')" id="queueFilters" :active="($filters['type'] ?? '') !== '' ? 1 : 0" label="Find a task type">
        <div>
            <label class="form-label" for="filterType">Task type</label>
            <input type="text" @class(['form-control', 'is-invalid' => $listRefusal?->concerns('type')]) id="filterType" name="type" value="{{ $filters['type'] ?? '' }}" spellcheck="false">
        </div>
        @if ($stateNow !== '')
            <input type="hidden" name="state" value="{{ $stateNow }}">
        @endif
    </x-filters>
    <x-card title="Tasks" id="queueTitle" testid="queue" flush>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($items === [])
            <x-empty testid="noQueueItems">No tasks found.</x-empty>
        @else
            <x-table label="The tasks" :headings="['Task', 'Status', 'Attempts', 'Next attempt', 'Error', 'Added', 'Log', 'Actions']" actions>
                @foreach ($items as $item)
                    @php($itemState = is_string($item->state) ? $item->state : $item->state->value)
                    <tr data-testid="queueItem" data-id="{{ $item->id }}">
                        <td>{{ \App\Support\Admin\Words::of($item->type) }}</td>
                        <td><span @class(['badge', 'bg-success-lt' => $itemState === 'done', 'bg-danger-lt' => $itemState === 'failed', 'bg-info-lt' => $itemState === 'running', 'bg-secondary-lt' => $itemState === 'waiting'])>{{ $stateWords[$itemState] ?? \App\Support\Admin\Words::of($itemState) }}</span></td>
                        <td>{{ $item->attempts }}</td>
                        <td data-minor><x-moment :at="$item->nextAttemptAt" /></td>
                        <td>{{ $item->lastError ?? '—' }}</td>
                        <td data-minor><x-moment :at="$item->createdAt" /></td>
                        <td data-minor>
                            @if ($item->requestId !== null)
                                <a href="{{ route('admin.log', ['requestId' => $item->requestId]) }}">See the log</a>
                            @else
                                <span class="text-secondary">—</span>
                            @endif
                        </td>
                        <td>
                            @if ($itemState === 'failed')
                                <x-permitted-action :when="$mayRetry" label="Try again" :testid="'retry-'.$item->id" small>
                                    <form method="post" action="{{ route('admin.jobs.retry', ['jobQueueItemId' => $item->id]) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-primary btn-sm" data-testid="retry-{{ $item->id }}">Try again<span class="visually-hidden">: {{ \App\Support\Admin\Words::of($item->type) }}</span></button>
                                    </form>
                                </x-permitted-action>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <div class="card-footer">
            <x-admin.pager :next="$next" :first="$first" />
        </div>
    </x-card>
</x-layouts.admin>
