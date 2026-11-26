{{--
    The background tasks (App\Http\Controllers\Admin\Jobs\ListJobQueueItems, ADM-1): $items is a page of
    listJobQueueItems and $cursor the page's cursor. Over it stands the list's bar (<x-list-bar>, $bar),
    drawn from what the list declares (App\Http\Controllers\Admin\Jobs\JobQueueList): Views, with a
    built-in view for each status; then one form with Status and Task type, sent by its one Apply; then
    Clear all. $items is null where the API refused, with $listRefusal then, shown above the tasks. $kept
    is the address's filters, for the pager. Each task is shown by its type in words, and its status by
    App\Support\Admin\JobWords, as the bar's choices are. A failed task can be tried again, drawn disabled,
    with the kit's sentence, where the person may not try it again, and See the log leads to
    its lines in the system log.

    Try again acts in place (public/assets/parts.js): it carries the list's filters, its page and its open
    view, and redraws the results. What it left is said as the notice ($done); its refusal is drawn beside
    the task's Try again ($rowRefusal, for $refusedFor), or as the notice where the task is not on this
    page ($refusal).
--}}
@php
    use App\Support\Admin\JobWords;
    use App\Support\Admin\Lists\ListDeclaration;
    use App\Support\Admin\Words;

    $rows = $items !== null ? $items->items : [];
    $carried = [...$kept, ...($cursor === null ? [] : [ListDeclaration::CURSOR => $cursor]), ...($view === null ? [] : [ListDeclaration::VIEW => $view])];
@endphp
<x-layouts.admin title="Background tasks">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Background tasks">Work the system does in the background, such as sending an email or a webhook. A task that failed stays here until you try it again.</x-page-header>
    @include('admin.jobs.tabs')

    <x-tab-panel>
        @if ($done !== null)
            <div class="alert alert-success" role="status" data-mh-notice data-testid="done">{{ $done }}</div>
        @endif
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" notice />
        @endif
        <x-list-bar :bar="$bar" label="Background tasks" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Tasks" id="queueTitle" testid="queue" flush>
                @if ($listRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
                @elseif ($rows === [])
                    <x-empty testid="noQueueItems">No tasks found.</x-empty>
                @else
                    <x-table label="The tasks" :headings="['Task', 'Status', 'Attempts', 'Next attempt', 'Error', 'Added', 'Log', 'Actions']" actions>
                        @foreach ($rows as $item)
                            @php($itemState = is_string($item->state) ? $item->state : $item->state->value)
                            <tr data-testid="queueItem" data-id="{{ $item->id }}">
                                <td>{{ Words::of($item->type) }}</td>
                                <td><span @class(['badge', 'bg-success-lt' => $itemState === 'done', 'bg-danger-lt' => $itemState === 'failed', 'bg-info-lt' => $itemState === 'running', 'bg-secondary-lt' => $itemState === 'waiting'])>{{ JobWords::queueState($item->state) }}</span></td>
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
                                        <x-permitted-action operation="retryJobQueueItem" label="Try again" :testid="'retry-'.$item->id" small>
                                            <form method="post" action="{{ route('admin.jobs.retry', ['jobQueueItemId' => $item->id]) }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::RESULTS }}">
                                                @csrf
                                                @foreach ($carried as $field => $value)
                                                    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                                @endforeach
                                                <button type="submit" class="btn btn-outline-primary btn-sm" data-testid="retry-{{ $item->id }}">Try again<span class="visually-hidden">: {{ Words::of($item->type) }}</span></button>
                                            </form>
                                        </x-permitted-action>
                                    @endif
                                </td>
                            </tr>
                            @if ($refusedFor === $item->id && $rowRefusal !== null)
                                <tr data-testid="retryRefused">
                                    <td colspan="8" data-label="Try again"><x-refusal :refusal="$rowRefusal" /></td>
                                </tr>
                            @endif
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :list="$items" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.jobs.queue', $kept) : null"
                               :previous="$items !== null && $items->previousCursor !== null ? route('admin.jobs.queue', [...$kept, 'cursor' => $items->previousCursor]) : null"
                               :next="$items !== null && $items->nextCursor !== null ? route('admin.jobs.queue', [...$kept, 'cursor' => $items->nextCursor]) : null" label="Pages of the background tasks" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
