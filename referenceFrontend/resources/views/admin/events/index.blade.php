{{--
    The list of events (App\Http\Controllers\Admin\Events\ListEvents, ADM-1, W-39, W-54): $events is a page
    of listManagedEvents, drafts and private ones among them, by first meeting; $state and $categoryId the
    filters in force, and $from and $until the days it is kept to (null for none), each a row of chips that are links; $categories the categories offered, with
    $categoriesRefusal where the API refused them. New event and Hold a room open their form in a modal,
    offered where $mayManage says the API lets the person manage events. A table that stacks on a phone.
--}}
@use('App\ApiClient\EventState')
@use('App\Support\Admin\Events\EventWords')
@php
    $link = static fn (?EventState $chosenState, ?string $chosenCategory): string => route('admin.events.index', array_filter(['state' => $chosenState?->value, 'categoryId' => $chosenCategory, 'from' => $from, 'until' => $until], static fn (?string $value): bool => $value !== null));
    $stateChips = [['label' => 'Every state', 'href' => $link(null, $categoryId), 'current' => $state === null]];
    foreach ([[EventState::Draft, 'Drafts'], [EventState::Published, 'Published'], [EventState::Private, 'Private'], [EventState::Canceled, 'Canceled']] as [$case, $label]) {
        $stateChips[] = ['label' => $label, 'href' => $link($case, $categoryId), 'current' => $state === $case];
    }
    $categoryChips = [['label' => 'Every category', 'href' => $link($state, null), 'current' => $categoryId === null]];
    foreach ($categories as $category) {
        $categoryChips[] = ['label' => $category->name, 'href' => $link($state, $category->id), 'current' => $categoryId === $category->id];
    }
    $filtered = $state !== null || $categoryId !== null || $from !== null || $until !== null;
@endphp
<x-layouts.admin title="Events">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Events">
        Every event, drafts and private uses of a room among them, by when each first meets.
        @if ($mayManage)
            <x-slot:actions>
                <a class="btn btn-primary" href="{{ route('admin.events.new') }}" data-mh-modal>New event</a>
                <a class="btn btn-outline-secondary" href="{{ route('admin.events.new', ['hold' => '1']) }}" data-mh-modal>Hold a room</a>
            </x-slot:actions>
        @endif
    </x-page-header>

    @include('admin.shared.done')
    @if ($from !== null || $until !== null)
        <p class="mb-2" data-testid="days">
            @if ($from !== null && $from === $until)
                Only the events that meet on {{ \DateTimeImmutable::createFromFormat('!Y-m-d', $from)->format('l j F') }}.
            @else
                Only the events that meet {{ $from === null ? '' : 'from '.\DateTimeImmutable::createFromFormat('!Y-m-d', $from)->format('j F Y') }} {{ $until === null ? '' : 'until '.\DateTimeImmutable::createFromFormat('!Y-m-d', $until)->format('j F Y') }}.
            @endif
            <a href="{{ route('admin.events.index') }}">Show every day</a>
        </p>
    @endif
    <x-chips label="Where they stand" :chips="$stateChips" class="mb-2" data-testid="stateChips" />
    @if (count($categoryChips) > 1)
        <x-chips label="Category" :chips="$categoryChips" class="mb-3" data-testid="categoryChips" />
    @endif
    @if ($categoriesRefusal !== null)
        <x-refusal :refusal="$categoriesRefusal" />
    @endif

    @if ($events->items === [])
        <div class="card">
            @if ($filtered)
                <x-empty icon="calendar-event" testid="noEventsMatch">
                    Nothing matches.
                    <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.events.index') }}">Show every event</a></x-slot:action>
                </x-empty>
            @else
                <x-empty icon="calendar-event" testid="noEvents">
                    No event yet. A new event starts as a draft, which nobody else sees until it is published.
                    @if ($mayManage)
                        <x-slot:action><a class="btn btn-primary" href="{{ route('admin.events.new') }}" data-mh-modal>New event</a></x-slot:action>
                    @endif
                </x-empty>
            @endif
        </div>
    @else
        <div class="card">
            <x-table label="Events" :headings="['Event', 'First meets', 'Where', 'Status', 'Who it is for', 'Registration']" data-testid="events">
                @foreach ($events->items as $managed)
                    @php($event = $managed->event)
                    <tr data-testid="eventRow">
                        <td>
                            <a href="{{ route('admin.events.show', ['eventId' => $event->id]) }}">{{ $event->title }}</a>
                            <div class="text-secondary small">{{ EventWords::type($event) }}</div>
                            @if ($managed->runEndsOn !== null)
                                <div class="text-secondary small" data-testid="runEnds">Its run ends on {{ EventWords::day($managed->runEndsOn) }}</div>
                            @endif
                        </td>
                        <td>
                            @if ($event->meetings === [])
                                <span class="text-secondary">No time yet</span>
                            @else
                                <x-moment :at="$event->meetings[0]->startsAt" />
                            @endif
                        </td>
                        <td>{{ EventWords::place($event->place) }}</td>
                        <td><span class="badge {{ EventWords::stateBadge($managed->state) }}">{{ EventWords::state($managed->state) }}</span></td>
                        <td>{{ $managed->private ? EventWords::PRIVATE : EventWords::audience($event->whoCanCome->audience) }}</td>
                        <td data-minor>{{ EventWords::registration($event->registration) }}</td>
                    </tr>
                @endforeach
            </x-table>
        </div>
        @if ($events->nextCursor !== null)
            <div class="mt-3">
                <a class="btn btn-outline-secondary" href="{{ route('admin.events.index', array_filter(['state' => $state?->value, 'categoryId' => $categoryId, 'from' => $from, 'until' => $until, 'cursor' => $events->nextCursor], static fn (?string $value): bool => $value !== null)) }}">The next page</a>
            </div>
        @endif
    @endif
</x-layouts.admin>
