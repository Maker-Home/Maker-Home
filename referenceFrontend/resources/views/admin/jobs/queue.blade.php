{{--
    The job queue (App\Http\Controllers\Admin\Jobs\ListJobQueueItems), filtered by state and kind of
    work. A failed item can be tried again.
--}}
<x-layouts.admin title="Job queue">
    <div class="page-header d-print-none">
        <h1 class="page-title">Job queue</h1>
        <p class="text-secondary mb-0">Work that follows from something that happened. A failed item stays here until it is tried again.</p>
    </div>
    @include('admin.jobs.tabs')
    <x-admin-notices :done="$done" :refusal="$refusal" />
    <section class="card mb-3" aria-labelledby="queueFilterTitle">
        <div class="card-header"><h2 class="card-title" id="queueFilterTitle">Which items</h2></div>
        <div class="card-body">
            <form method="get" action="{{ route('admin.jobs.queue') }}" class="row g-2 align-items-end">
                <div class="col-12 col-md-4">
                    <label class="form-label" for="filterState">State</label>
                    <select class="form-select" id="filterState" name="state">
                        <option value="">Any</option>
                        @foreach ($states as $state)
                            <option value="{{ $state->value }}" @selected(($filters['state'] ?? '') === $state->value)>{{ $state->value }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="filterKind">Kind of work</label>
                    <input type="text" @class(['form-control', 'is-invalid' => $listRefusal?->concerns('kind')]) id="filterKind" name="kind" value="{{ $filters['kind'] ?? '' }}">
                </div>
                <div class="col-12 col-md-2">
                    <button type="submit" class="btn btn-primary w-100">Show</button>
                </div>
            </form>
        </div>
    </section>
    <section class="card" aria-labelledby="queueTitle" data-testid="queue">
        <div class="card-header"><h2 class="card-title" id="queueTitle">Items</h2></div>
        @if ($listRefusal !== null)
            <div class="card-body"><x-refusal :refusal="$listRefusal" /></div>
        @elseif ($items === [])
            <div class="card-body"><p class="mb-0 text-secondary">No item on this page.</p></div>
        @else
            <div class="table-responsive" tabindex="0" role="region" aria-label="The items, which scroll sideways on a narrow screen">
                <table class="table card-table table-vcenter">
                    <thead>
                        <tr>
                            <th scope="col">Kind</th>
                            <th scope="col">State</th>
                            <th scope="col">Attempts</th>
                            <th scope="col">Next attempt</th>
                            <th scope="col">Last error</th>
                            <th scope="col">Made</th>
                            <th scope="col">Request</th>
                            <th scope="col"><span class="visually-hidden">What can be done</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($items as $item)
                            @php $itemState = is_string($item->state) ? $item->state : $item->state->value; @endphp
                            <tr data-testid="queueItem" data-id="{{ $item->id }}">
                                <td>{{ $item->kind }}</td>
                                <td><span @class(['badge', 'bg-success-lt' => $itemState === 'done', 'bg-danger-lt' => $itemState === 'failed', 'bg-info-lt' => $itemState === 'running', 'bg-secondary-lt' => $itemState === 'waiting'])>{{ $itemState }}</span></td>
                                <td>{{ $item->attempts }}</td>
                                <td><x-moment :at="$item->nextAttemptAt" :zone="$zone" /></td>
                                <td>{{ $item->lastError ?? '—' }}</td>
                                <td><x-moment :at="$item->createdAt" :zone="$zone" /></td>
                                <td>
                                    @if ($item->requestId !== null)
                                        <a href="{{ route('admin.log', ['requestId' => $item->requestId]) }}"><code>{{ $item->requestId }}</code></a>
                                    @else
                                        <span class="text-secondary">—</span>
                                    @endif
                                </td>
                                <td>
                                    @if ($itemState === 'failed')
                                        <form method="post" action="{{ route('admin.jobs.retry', ['jobQueueItemId' => $item->id]) }}">
                                            @csrf
                                            <button type="submit" class="btn btn-outline-primary btn-sm">Try again<span class="visually-hidden"> the {{ $item->kind }} item</span></button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="card-footer">
            <x-admin.pager :next="$next" :first="$first" />
        </div>
    </section>
</x-layouts.admin>
