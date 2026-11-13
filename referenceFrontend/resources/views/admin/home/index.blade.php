{{--
    The admin home (App\Http\Controllers\Admin\Home\ShowHome): the queues given to a role the person
    holds, each with its count (QUE-1). $queues is null where the API refused: with $refusal, or without
    one where the refusal was that the person works no queue.
--}}
@use('App\Support\Admin\Words')
<x-layouts.admin title="Admin">
    <div class="page-header d-print-none">
        <h1 class="page-title">Your queues</h1>
    </div>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
    @elseif ($queues === null)
        <div class="card"><div class="card-body"><p class="mb-0" data-testid="noQueues">No queue is given to a role you hold. The other admin screens are in the menu.</p></div></div>
    @elseif ($queues->items === [] && $cursor === null)
        <div class="card"><div class="card-body"><p class="mb-0" data-testid="noQueues">No queue is given to a role you hold.</p></div></div>
    @else
        <section class="card" aria-labelledby="queuesTitle">
            <div class="card-header"><h2 class="card-title" id="queuesTitle">Queues</h2></div>
            <ul class="list-group list-group-flush" data-testid="queues">
                @foreach ($queues->items as $queue)
                    @php $key = $queue->key instanceof \BackedEnum ? (string) $queue->key->value : $queue->key; @endphp
                    <li class="list-group-item d-flex justify-content-between align-items-center" data-testid="queue-{{ $key }}">
                        <a href="{{ route('admin.queues.show', ['queueKey' => $key]) }}">{{ Words::of($queue->key) }}</a>
                        <span class="badge bg-secondary-lt" data-testid="count">{{ $queue->count }} <span class="visually-hidden">items</span></span>
                    </li>
                @endforeach
            </ul>
            <x-admin.pager footer :first="$cursor !== null ? route('admin.home') : null" :next="$queues->nextCursor !== null ? route('admin.home', ['cursor' => $queues->nextCursor]) : null" label="Pages of the queues" />
        </section>
    @endif
</x-layouts.admin>
