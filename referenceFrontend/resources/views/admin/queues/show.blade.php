{{--
    A queue's items (App\Http\Controllers\Admin\Queues\ShowQueue, QUE-2): each item's record and where
    it is fixed ($links, by item, null where it leads nowhere the person may go), since when, who took it
    and its notes, with taking, taking again, letting go and adding a note. An item leaves the queue when
    its fact changes. An item of the security events says what was refused, against what and how often,
    as far as the API gives it to the person. An item about a registration says its class, its first day
    and what it needs ($notEarned, by item: App\Http\Controllers\Admin\Queues\NotEarnedItems). Over the items stands the list's bar (<x-list-bar>, $bar), drawn
    from what the list declares (App\Http\Controllers\Admin\Queues\QueueItemsList): Taken, sent by its Apply,
    then Clear all, which redraw the bar and the items in place, the address following; the items stand as cards in columns that add themselves on a wide screen. $personId is the
    signed-in person's, to offer what they took. A payment's item whose refund for a canceled event was not
    made says why, with the amount owed (App\Support\Admin\QueueWords::refundNotMade()), and under it
    Refund (not for one paid outside this site) and Record a refund made outside, each opening the payment's
    own form in a modal holding the amount owed and the item's lines (App\Http\Controllers\Admin\Money\Payments\RefundOfItem),
    each drawn disabled where the person may not make the call its form makes. An item of instructor pay says whose
    pay it is, how much, for which class and where it stands (QueueWords::instructorEarning()). An item of the
    listings to post names its event and what is due at its place (QueueWords::eventListing()), and leads to the event's card "Posted to". An item out of step with the source says what the source should show of its
    person, the two days paid through where both are given, whose record at the source judges them and what the hourly write of the roll last did for them (QueueWords::sourceRollWanted(), sourceRollDays(), sourceRollJudgedBy(), sourceRollWrite()), and leads to the membership's page. List settings opens the queue's settings in a modal, and
    is drawn disabled where the person may not change them. Every form carries the filter and the page it was sent from, a note's form its
    idempotency key (App\Support\Admin\IdempotencyKeys), and an answer about an item no longer on this
    page is shown at the top of the items.

    Every form of an item acts in place (public/assets/parts.js) and redraws the items with their pager
    (ShowQueue::ITEMS), and so does a save of List settings, in its modal. What each did is said as the
    notice; a refusal is drawn in its item, beside its form. A refund recorded outside from an item
    redraws the items with their pager once its modal closes; a refusal is drawn in the modal. A refund
    ordered from an item leads on to the order's page, where it is confirmed.
--}}
@use('App\Support\Admin\Words')
@use('App\Support\Admin\QueueWords')
@use('App\Http\Controllers\Admin\Queues\QueueItemForm')
@use('App\Http\Controllers\Admin\Money\Payments\RefundOfItem')
@inject('keys', 'App\Support\Admin\IdempotencyKeys')
@php
    $filterQuery = $takenFilter === null ? [] : ['taken' => $takenFilter];
    $onPage = array_map(static fn ($item): string => $item->id, $items->items);
    $answeredItem = QueueItemForm::itemOf($faults->form);
    $word = static fn (string $of, \BackedEnum|string $value): string => trim(view('admin.queues.words', ['of' => $of, 'value' => $value])->render());
    $gone = $answeredItem !== null && ! in_array($answeredItem, $onPage, true) ? $faults->refusalFor((string) $faults->form) : null;
@endphp
<x-layouts.admin :title="QueueWords::title($queue, 2)">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="QueueWords::title($queue, 2)" :back="route('admin.home')" back-label="Needs Attention">
        <x-slot:actions>
            <x-permitted-action operation="changeQueue" label="List settings" testid="listSettings">
                <a class="btn btn-outline-secondary" href="{{ route('admin.queues.settings', ['queueKey' => $queue->value]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Queues\ShowQueue::ITEMS }}" data-testid="listSettings">List settings</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')

    <x-list-bar :bar="$bar" :label="QueueWords::title($queue, 2)" class="mb-3" />

    <x-list-bar.results>
        <div id="{{ \App\Http\Controllers\Admin\Queues\ShowQueue::ITEMS }}" data-mh-part>
            @if ($gone !== null)
                <div class="mb-3" data-testid="itemGone">
                    <p class="mb-1">That item is no longer on this page.</p>
                    <x-refusal :refusal="$gone" />
                </div>
            @endif
            @if ($items->items === [])
                <div class="card"><x-empty testid="emptyQueue">Nothing is in this list now.</x-empty></div>
            @else
                <x-grid data-testid="queueItems">
                    @foreach ($items->items as $item)
                        @php
                            $type = $item->record->type instanceof \BackedEnum ? (string) $item->record->type->value : $item->record->type;
                            $takenByMe = $item->takenBy !== null && $item->takenBy->id === $personId;
                        @endphp
                            <section class="card" aria-labelledby="item-{{ $item->id }}" data-testid="queueItem">
                                <div class="card-header">
                                    <h2 class="card-title" id="item-{{ $item->id }}">
                                        @if ($item->person !== null)
                                            <x-person-link :id="$item->person->id" :name="$item->person->name" />
                                        @elseif ($item->securityEvent !== null)
                                            {{ $word('event', $item->securityEvent->type) }}, {{ $item->securityEvent->count === 1 ? 'once' : $item->securityEvent->count.' times' }}
                                        @elseif ($item->refundNotMade !== null)
                                            A refund not made
                                        @else
                                            {{ QueueWords::record($queue, $type) ?? $word('record', $type) }}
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
                                    @if ($item->refundNotMade !== null)
                                        <p data-testid="itemRefundNotMade">{{ QueueWords::refundNotMade($item->refundNotMade) }}</p>
                                        <div class="btn-list mb-3">
                                            @if (QueueWords::refundsHere($item->refundNotMade))
                                                <x-permitted-action operation="orderRefund" label="Refund" testid="itemRefund">
                                                    <a class="btn btn-primary" href="{{ route('admin.payments.refund', ['paymentId' => $item->record->id, ...RefundOfItem::query($item->refundNotMade)]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Queues\ShowQueue::ITEMS }}" data-testid="itemRefund">Refund</a>
                                                </x-permitted-action>
                                            @endif
                                            <x-permitted-action operation="recordOutsideRefund" label="Record a refund made outside" testid="itemOutsideRefund">
                                                <a class="btn btn-outline-primary" href="{{ route('admin.payments.outsideRefund', ['paymentId' => $item->record->id, ...RefundOfItem::query($item->refundNotMade)]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Queues\ShowQueue::ITEMS }}" data-testid="itemOutsideRefund">Record a refund made outside</a>
                                            </x-permitted-action>
                                        </div>
                                    @endif
                                    @if ($item->sourceRoll !== null)
                                        <p data-testid="itemSourceRoll">
                                            {{ QueueWords::sourceRollWanted($item->sourceRoll) }}
                                            @if (QueueWords::sourceRollDays($item->sourceRoll) !== null)
                                                <span class="d-block text-secondary">{{ QueueWords::sourceRollDays($item->sourceRoll) }}</span>
                                            @endif
                                            @if (QueueWords::sourceRollJudgedBy($item->sourceRoll) !== null)
                                                <span class="d-block text-secondary" data-testid="itemSourceRollJudgedBy">{{ QueueWords::sourceRollJudgedBy($item->sourceRoll) }}</span>
                                            @endif
                                            @if ($item->sourceRoll->lastWrite !== null)
                                                <span class="d-block text-secondary" data-testid="itemSourceRollLastWrite">Last written <x-moment :at="$item->sourceRoll->lastWrite->at" />: {{ QueueWords::sourceRollWrite($item->sourceRoll->lastWrite) }}</span>
                                            @endif
                                        </p>
                                    @endif
                                    @if ($item->eventListing !== null)
                                        <p data-testid="itemEventListing">{{ QueueWords::eventListing($item->eventListing) }}</p>
                                    @endif
                                    @if ($item->instructorEarning !== null)
                                        <p data-testid="itemInstructorEarning">{{ QueueWords::instructorEarning($item->instructorEarning, $item->person?->name) }}</p>
                                    @endif
                                    @if (($notEarned[$item->id]['line'] ?? null) !== null)
                                        <p data-testid="itemRegistration">{{ $notEarned[$item->id]['line'] }}</p>
                                    @endif
                                    <dl class="row mb-3">
                                        @if ($item->securityEvent !== null)
                                            <dt class="col-5">What happened</dt>
                                            <dd class="col-7" data-testid="eventType">{{ $word('event', $item->securityEvent->type) }}</dd>
                                            @if ($item->securityEvent->rateLimitClass !== null)
                                                <dt class="col-5">Limit</dt>
                                                <dd class="col-7">{{ Words::of($item->securityEvent->rateLimitClass) }}{{ $item->securityEvent->countedBy !== null ? ', per '.(str_starts_with($word('per', $item->securityEvent->countedBy), 'IP') ? $word('per', $item->securityEvent->countedBy) : lcfirst($word('per', $item->securityEvent->countedBy))) : '' }}</dd>
                                            @endif
                                            <dt class="col-5">Who or what</dt>
                                            <dd class="col-7" data-testid="eventSubject">
                                                @if ($item->securityEvent->subject !== null)
                                                    <code>{{ $item->securityEvent->subject }}</code>
                                                @else
                                                    <span class="text-secondary">Not shown to you</span>
                                                @endif
                                            </dd>
                                            <dt class="col-5">How many times</dt>
                                            <dd class="col-7" data-testid="eventCount">{{ $item->securityEvent->count }}</dd>
                                        @endif
                                        <dt class="col-5">Waiting since</dt>
                                        <dd class="col-7"><x-moment :at="$item->since" /></dd>
                                        <dt class="col-5">Taken by</dt>
                                        <dd class="col-7" data-testid="takenBy">
                                            @if ($item->takenAt === null)
                                                Nobody
                                            @elseif ($item->takenBy === null)
                                                Taken by someone you may not see, <x-moment :at="$item->takenAt" />
                                            @else
                                                {{ $item->takenBy->name }}, <x-moment :at="$item->takenAt" />
                                            @endif
                                        </dd>
                                    </dl>
                                    @if ($item->takenAt === null)
                                        <form method="post" action="{{ route('admin.queues.take', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" class="mb-3" data-mh-target="{{ \App\Http\Controllers\Admin\Queues\ShowQueue::ITEMS }}">
                                            @csrf
                                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Queues\QueueItemForm::name('take', $item->id), $item->etag)" />
                                            @include('admin.queues.backTo')
                                            <button type="submit" class="btn btn-primary">Take it</button>
                                        </form>
                                    @elseif ($takenByMe)
                                        <p class="text-secondary" data-testid="takeLapses">The item stops being yours after a while. Press Keep it to hold on to it.</p>
                                        <div class="btn-list mb-3">
                                            <form method="post" action="{{ route('admin.queues.take', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Queues\ShowQueue::ITEMS }}">
                                                @csrf
                                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Queues\QueueItemForm::name('take', $item->id), $item->etag)" />
                                                @include('admin.queues.backTo')
                                                <button type="submit" class="btn btn-primary">Keep it</button>
                                            </form>
                                            <form method="post" action="{{ route('admin.queues.release', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Queues\ShowQueue::ITEMS }}">
                                                @csrf
                                                <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Queues\QueueItemForm::name('release', $item->id), $item->etag)" />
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
                                    <form method="post" action="{{ route('admin.queues.note', ['queueKey' => $queue->value, 'queueItemId' => $item->id]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Queues\ShowQueue::ITEMS }}">
                                        @csrf
                                        @include('admin.queues.backTo')
                                        <input type="hidden" name="{{ \App\Support\Admin\IdempotencyKeys::FIELD }}" value="{{ $keys->forForm(request(), QueueItemForm::name('note', $item->id)) }}">
                                        @include('admin.shared.field', ['form' => QueueItemForm::name('note', $item->id), 'field' => 'text', 'name' => 'text', 'label' => 'Add a note', 'type' => 'textarea', 'required' => true, 'value' => ''])
                                        <button type="submit" class="btn btn-outline-primary">Add the note</button>
                                    </form>
                                </div>
                            </section>
                    @endforeach
                </x-grid>
            @endif
            @if ($items->items !== [] || $cursor !== null)
                <div class="card mt-3">
                    <x-admin.pager :list="$items" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.queues.show', ['queueKey' => $queue->value, ...$filterQuery]) : null" :previous="$items->previousCursor !== null ? route('admin.queues.show', ['queueKey' => $queue->value, ...$filterQuery, 'cursor' => $items->previousCursor]) : null" :next="$items->nextCursor !== null ? route('admin.queues.show', ['queueKey' => $queue->value, ...$filterQuery, 'cursor' => $items->nextCursor]) : null" label="Pages of the list" />
                </div>
            @endif
        </div>
    </x-list-bar.results>
</x-layouts.admin>
