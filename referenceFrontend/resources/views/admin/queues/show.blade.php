{{--
    A queue's items (App\Http\Controllers\Admin\Queues\ShowQueue, QUE-2): each item's record and where
    it is fixed ($links, by item, null where it leads nowhere the person may go), since when, who took it
    and its notes, with taking, taking again, letting go and adding a note. An item leaves the queue when
    its fact changes. An item of the security events says what was refused, against what and how often,
    as far as the API gives it to the person. $personId is the signed-in person's, to offer what they took; $mayManage whether
    they may change the queue's settings. Every form carries the filter and the page it was sent from,
    a note's form its idempotency key (App\Support\Admin\IdempotencyKeys),
    and an answer about an item no longer on this page is shown above the list.
--}}
@use('App\Support\Admin\Words')
@use('App\Http\Controllers\Admin\Queues\QueueItemForm')
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php
    $filterQuery = $takenFilter === null ? [] : ['taken' => $takenFilter];
    $onPage = array_map(static fn ($item): string => $item->id, $items->items);
    $answeredItem = QueueItemForm::itemOf($faults->form);
    $gone = $answeredItem !== null && ! in_array($answeredItem, $onPage, true) ? $faults->refusalFor((string) $faults->form) : null;
@endphp
<x-layouts.admin :title="Words::of($queue)">
    <div class="page-header d-print-none">
        <div class="row align-items-center g-2">
            <div class="col">
                <div class="page-pretitle"><a href="{{ route('admin.home') }}">Your queues</a></div>
                <h1 class="page-title">{{ Words::of($queue) }}</h1>
            </div>
            @if ($mayManage)
                <div class="col-auto">
                    <a class="btn btn-outline-secondary" href="{{ route('admin.queues.settings', ['queueKey' => $queue->value]) }}">The queue's settings</a>
                </div>
            @endif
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
    @if ($gone !== null)
        <div data-testid="itemGone">
            <p class="mb-1">The item that answer is about is not on this page now.</p>
            <x-refusal :refusal="$gone" />
        </div>
    @endif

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
                                @elseif ($item->securityEvent !== null)
                                    {{ Words::of($item->securityEvent->kind) }}, {{ $item->securityEvent->count === 1 ? 'once' : $item->securityEvent->count.' times' }}
                                @else
                                    {{ Words::of($kind) }} {{ $item->record->id }}
                                @endif
                            </h2>
                            @if ($links[$item->id] !== null)
                                <div class="card-actions"><a class="btn btn-outline-primary" href="{{ $links[$item->id]['address'] }}" data-testid="itemLeadsTo">{{ $links[$item->id]['label'] }}</a></div>
                            @endif
                        </div>
                        <div class="card-body">
                            @include('admin.shared.formRefusal', ['form' => QueueItemForm::name('take', $item->id)])
                            @include('admin.shared.formRefusal', ['form' => QueueItemForm::name('release', $item->id)])
                            @include('admin.shared.formRefusal', ['form' => QueueItemForm::name('note', $item->id)])
                            <dl class="row mb-3">
                                <dt class="col-5 col-md-3">About</dt>
                                <dd class="col-7 col-md-9">{{ Words::of($kind) }}</dd>
                                @if ($item->securityEvent !== null)
                                    <dt class="col-5 col-md-3">What</dt>
                                    <dd class="col-7 col-md-9" data-testid="eventKind">{{ Words::of($item->securityEvent->kind) }}</dd>
                                    @if ($item->securityEvent->rateLimitClass !== null)
                                        <dt class="col-5 col-md-3">Limit</dt>
                                        <dd class="col-7 col-md-9">{{ Words::of($item->securityEvent->rateLimitClass) }}{{ $item->securityEvent->countedBy !== null ? ', counted by '.strtolower(Words::of($item->securityEvent->countedBy)) : '' }}</dd>
                                    @endif
                                    <dt class="col-5 col-md-3">Against</dt>
                                    <dd class="col-7 col-md-9" data-testid="eventSubject">
                                        @if ($item->securityEvent->subject !== null)
                                            <code>{{ $item->securityEvent->subject }}</code>
                                        @else
                                            <span class="text-secondary">Not shown to you</span>
                                        @endif
                                    </dd>
                                    <dt class="col-5 col-md-3">Times</dt>
                                    <dd class="col-7 col-md-9" data-testid="eventCount">{{ $item->securityEvent->count }}</dd>
                                @endif
                                <dt class="col-5 col-md-3">Since</dt>
                                <dd class="col-7 col-md-9"><x-moment :at="$item->since" /></dd>
                                <dt class="col-5 col-md-3">Taken by</dt>
                                <dd class="col-7 col-md-9" data-testid="takenBy">
                                    @if ($item->takenAt === null)
                                        Nobody
                                    @elseif ($item->takenBy === null)
                                        Taken, <x-moment :at="$item->takenAt" />
                                    @else
                                        {{ $item->takenBy->name }}, <x-moment :at="$item->takenAt" />
                                    @endif
                                </dd>
                            </dl>
                            @if ($item->takenAt === null)
                                <form method="post" action="{{ route('admin.queues.take', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" class="mb-3">
                                    @csrf
                                    @include('admin.queues.backTo')
                                    <button type="submit" class="btn btn-primary">Take it</button>
                                </form>
                            @elseif ($takenByMe)
                                <p class="text-secondary" data-testid="takeLapses">Your take lapses after a while unless you take it again.</p>
                                <div class="btn-list mb-3">
                                    <form method="post" action="{{ route('admin.queues.take', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}">
                                        @csrf
                                        @include('admin.queues.backTo')
                                        <button type="submit" class="btn btn-primary">Take it again</button>
                                    </form>
                                    <form method="post" action="{{ route('admin.queues.release', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}">
                                        @csrf
                                        @include('admin.queues.backTo')
                                        <button type="submit" class="btn btn-secondary">Let it go</button>
                                    </form>
                                </div>
                            @endif
                            <h3 class="h4">Notes</h3>
                            @if ($item->notes === [])
                                <p class="text-secondary">No notes yet.</p>
                            @else
                                <ul class="list-unstyled" data-testid="notes">
                                    @foreach ($item->notes as $note)
                                        <li class="mb-2">
                                            <div class="text-secondary small">@if ($note->by !== null){{ $note->by->name }}, @endif<x-moment :at="$note->at" /></div>
                                            <div>{{ $note->text }}</div>
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            <form method="post" action="{{ route('admin.queues.note', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}">
                                @csrf
                                @include('admin.queues.backTo')
                                <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), QueueItemForm::name('note', $item->id)) }}">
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
