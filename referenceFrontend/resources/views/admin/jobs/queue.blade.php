{{--
    The background jobs, a page of jobs under the list's bar, with Try again on a failed job and See the log on
    each (ADM-1). $items is a page of the API's list, or null where the API refused, with $listRefusal then;
    $cursor the page's cursor; $bar the list's bar; $kept the address's filters, for the pager; $rowRefusal the
    refusal of a Try again, drawn beside the job's Try again where $refusedFor names a job on this page, or said
    by the page's notice. A job is shown by its type in words and its status as the bar's choices are. Try again
    is drawn disabled with the kit's sentence where the person may not try it, and acts in place, carrying the
    list's filters, its page and its open view and redrawing the results, with what it left said by the page's
    notice.
--}}
@php
    use App\Enums\Tone;
    use App\Support\Admin\JobWords;
    use App\Support\Admin\Lists\ListDeclaration;
    use App\Support\Admin\Words;

    $rows = $items !== null ? $items->items : [];
    $carried = [...$kept, ...($cursor === null ? [] : [ListDeclaration::CURSOR => $cursor]), ...($view === null ? [] : [ListDeclaration::VIEW => $view])];
@endphp
<x-layouts.admin title="Background jobs">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Background jobs">Work the system does in the background, such as sending a message or a webhook. A job that failed stays here until you try it again.</x-page-header>
    @include('admin.jobs.tabs')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="Background jobs" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Jobs" id="jobQueueTitle" testid="jobQueue" flush>
                @if ($listRefusal !== null)
                    <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
                @elseif ($rows === [])
                    <x-empty testid="noJobQueueItems">No jobs found.</x-empty>
                @else
                    <x-table label="The jobs" :headings="['Job', 'Status', 'Attempts', 'Next attempt', 'Error', 'Added', 'Log', 'Actions']" actions>
                        @foreach ($rows as $item)
                            @php($itemState = is_string($item->state) ? $item->state : $item->state->value)
                            <tr data-testid="jobQueueItem" data-id="{{ $item->id }}">
                                <td>{{ Words::of($item->type) }}</td>
                                <td><x-status :tone="match ($itemState) { 'done' => Tone::Success, 'failed' => Tone::Danger, 'running' => Tone::Info, default => Tone::Neutral }">{{ JobWords::queueState($item->state) }}</x-status></td>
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
                                                <x-button small :of="Words::of($item->type)" :testid="'retry-'.$item->id">Try again</x-button>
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
                <x-pager :list="$items" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.jobs.queue', $kept) : null"
                               :previous="$items !== null && $items->previousCursor !== null ? route('admin.jobs.queue', [...$kept, 'cursor' => $items->previousCursor]) : null"
                               :next="$items !== null && $items->nextCursor !== null ? route('admin.jobs.queue', [...$kept, 'cursor' => $items->nextCursor]) : null" label="Pages of the background jobs" />
            </x-card>
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
