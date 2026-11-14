{{--
    A queue's items (App\Http\Controllers\Admin\Queues\ShowQueue, QUE-2): each item's record, since
    when, who took it and its notes, with taking, letting go and adding a note. An item leaves the queue
    when its fact changes. $personId is the signed-in person's, to offer letting go of what they took.
--}}
@use('App\Support\Admin\Words')
@use('App\Http\Controllers\Admin\Queues\QueueItemForm')
@php
    $filterQuery = $takenFilter === null ? [] : ['taken' => $takenFilter];
@endphp
<x-layouts.admin :title="Words::of($queue)">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.home') }}">Your queues</a></div>
                <h1 class="page-title">{{ Words::of($queue) }}</h1>
            </div>
            <div class="col-auto">
                <nav aria-label="Which items">
                    <ul class="nav nav-pills">
                        @foreach (['' => 'All', 'no' => 'Not taken', 'yes' => 'Taken'] as $value => $label)
                            @php $current = ($takenFilter ?? '') === $value; @endphp
                            <li class="nav-item">
                                <a @class(['nav-link', 'active' => $current]) href="{{ route('admin.queues.show', ['queueKey' => $queue->value, ...($value === '' ? [] : ['taken' => $value])]) }}" @if ($current) aria-current="page" @endif>{{ $label }}</a>
                            </li>
                        @endforeach
                    </ul>
                </nav>
            </div>
        </div>
    </div>

    @include('admin.shared.done')

    @if ($items->items === [])
        <div class="card"><div class="card-body"><p class="mb-0" data-testid="emptyQueue">Nothing is in this queue now.</p></div></div>
    @else
        <div class="row row-cards" data-testid="queueItems">
            @foreach ($items->items as $item)
                @php
                    $kind = $item->record->kind instanceof \BackedEnum ? (string) $item->record->kind->value : $item->record->kind;
                    $takenByMe = $item->takenBy !== null && $item->takenBy->id === $personId;
                @endphp
                <div class="col-12">
                    <section class="card" aria-labelledby="item-{{ $item->id }}" data-testid="queueItem">
                        <div class="card-header">
                            <h2 class="card-title" id="item-{{ $item->id }}">
                                @if ($item->person !== null)
                                    <a href="{{ route('admin.people.show', ['personId' => $item->person->id]) }}">{{ $item->person->name }}</a>
                                @else
                                    {{ Words::of($kind) }} {{ $item->record->id }}
                                @endif
                            </h2>
                        </div>
                        <div class="card-body">
                            @include('admin.shared.formRefusal', ['form' => QueueItemForm::name('take', $item->id)])
                            @include('admin.shared.formRefusal', ['form' => QueueItemForm::name('release', $item->id)])
                            @include('admin.shared.formRefusal', ['form' => QueueItemForm::name('note', $item->id)])
                            <dl class="row mb-3">
                                <dt class="col-5 col-md-3">About</dt>
                                <dd class="col-7 col-md-9">{{ Words::of($kind) }}</dd>
                                <dt class="col-5 col-md-3">Since</dt>
                                <dd class="col-7 col-md-9">{{ Words::moment($item->since) }}</dd>
                                <dt class="col-5 col-md-3">Taken by</dt>
                                <dd class="col-7 col-md-9" data-testid="takenBy">
                                    @if ($item->takenBy === null)
                                        Nobody
                                    @else
                                        {{ $item->takenBy->name }}, {{ Words::moment($item->takenAt) }}
                                    @endif
                                </dd>
                            </dl>
                            @if ($item->takenBy === null)
                                <form method="post" action="{{ route('admin.queues.take', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" class="mb-3">
                                    @csrf
                                    @if ($takenFilter !== null)<input type="hidden" name="taken" value="{{ $takenFilter }}">@endif
                                    <button type="submit" class="btn btn-primary">Take it</button>
                                </form>
                            @elseif ($takenByMe)
                                <form method="post" action="{{ route('admin.queues.release', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" class="mb-3">
                                    @csrf
                                    @if ($takenFilter !== null)<input type="hidden" name="taken" value="{{ $takenFilter }}">@endif
                                    <button type="submit" class="btn btn-secondary">Let it go</button>
                                </form>
                            @endif
                            <h3 class="h4">Notes</h3>
                            @if ($item->notes === [])
                                <p class="text-secondary">No notes yet.</p>
                            @else
                                <ul class="list-unstyled" data-testid="notes">
                                    @foreach ($item->notes as $note)
                                        <li class="mb-2">
                                            <div class="text-secondary small">@if ($note->by !== null){{ $note->by->name }}, @endif{{ Words::moment($note->at) }}</div>
                                            <div>{{ $note->text }}</div>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            <form method="post" action="{{ route('admin.queues.note', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}">
                                @csrf
                                @if ($takenFilter !== null)<input type="hidden" name="taken" value="{{ $takenFilter }}">@endif
                                @include('admin.shared.field', ['form' => QueueItemForm::name('note', $item->id), 'field' => 'text', 'name' => 'text', 'label' => 'Add a note', 'type' => 'textarea', 'required' => true, 'value' => ''])
                                <button type="submit" class="btn btn-outline-primary">Add the note</button>
                            </form>
                        </div>
                    </section>
                </div>
            @endforeach
        </div>
    @endif
    @if ($items->items !== [] || $cursor !== null)
        <div class="card mt-3">
            <x-admin.pager footer :first="$cursor !== null ? route('admin.queues.show', ['queueKey' => $queue->value, ...$filterQuery]) : null" :next="$items->nextCursor !== null ? route('admin.queues.show', ['queueKey' => $queue->value, ...$filterQuery, 'cursor' => $items->nextCursor]) : null" label="Pages of the queue" />
        </div>
    @endif
</x-layouts.admin>
