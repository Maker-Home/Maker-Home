{{--
    The list of events (App\Http\Controllers\Admin\Events\ListEvents, ADM-1, W-39, W-54): $events is a page
    of listEvents, drafts and private ones among them, by first meeting. Over it stands the list's
    bar (<x-list-bar>, $bar), drawn from what the list declares (App\Http\Controllers\Admin\Events\EventList):
    Views, with the built-in views and the saved views of the list's report; then one form with Status,
    Category and Meets, the rest under Add filter, sent by its one Apply; then Clear all. Export of the
    list's report, with every filter of the address, stands in the header, drawn disabled for a person who
    may not run reports; a refusal of Export, or of a saved view's form, is shown above the bar. $filtered says whether a
    filter is set, and $kept and $cursor are the address's filters and page, for the pager. New event and
    Book an area open their form in a modal, and are drawn disabled where $mayManage says the person may
    not manage events; each saves into the new event's page, so it is a page of its own. Posting defaults
    opens where each place posts a class and a general event by default (EVT-38) in a modal, drawn
    disabled in the same way, and its save redraws the list's results under it. Each row names the event, which leads to its page carrying the list's address ($bar->from), so
    that page steps through this list. A table that stacks on a phone. The run, set only by an event's
    All events of the run (EventList::RUN), is drawn above the bar as "One run" with Remove filter, a part
    of its own (ListBar::ELSEWHERE) whose link draws the list again in place.
--}}
@use('App\Support\Admin\Events\EventWords')
@php
    $firstPage = $cursor !== null ? route('admin.events.index', $kept) : null;
@endphp
<x-layouts.admin title="Events">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Events">
        Every event, drafts and private uses of an area among them, by when each first meets.
        <x-slot:actions>
            @if ($bar->export !== null)
                <x-admin.list-export :export="$bar->export" />
            @endif
            <x-permitted-action :when="$mayManage" label="New event" testid="newEvent">
                <a class="btn btn-primary" href="{{ route('admin.events.new') }}" data-mh-modal data-mh-page data-testid="newEvent">New event</a>
            </x-permitted-action>
            <x-permitted-action :when="$mayManage" label="Book an area" testid="bookArea">
                <a class="btn btn-outline-secondary" href="{{ route('admin.events.new', ['hold' => '1']) }}" data-mh-modal data-mh-page data-testid="bookArea">Book an area</a>
            </x-permitted-action>
            <x-permitted-action :when="$mayManage" :label="\App\Support\Admin\Events\ListingWords::DEFAULTS" testid="postingDefaults">
                <a class="btn btn-outline-secondary" href="{{ route('admin.events.postingDefaults') }}" data-mh-modal data-mh-target="{{ \App\Support\Admin\Lists\ListBar::RESULTS }}" data-testid="postingDefaults">{{ \App\Support\Admin\Events\ListingWords::DEFAULTS }}</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>

    @include('admin.shared.done')
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Reports\ExportListReport::FORM])
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])

    <div id="{{ \App\Support\Admin\Lists\ListBar::ELSEWHERE }}" data-mh-part>
        @foreach ($bar->setElsewhere as $run)
            <p class="mb-3" data-testid="oneRun"><span class="badge bg-secondary-lt">One run</span> <a href="{{ $run->clear }}" data-mh-target="listElsewhere listBar listResults listExport" data-testid="removeRun">Remove filter</a></p>
        @endforeach
    </div>

    <x-list-bar :bar="$bar" label="Events" class="mb-3" />

    <x-list-bar.results>
        @if ($events->items === [])
            <div class="card">
                @if ($filtered)
                    <x-empty icon="calendar-event" testid="noEventsMatch">
                        No results.
                        <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.events.index') }}" data-mh-target="{{ \App\Support\Admin\Lists\ListBar::TARGET }}">Show every event</a></x-slot:action>
                    </x-empty>
                @else
                    <x-empty icon="calendar-event" testid="noEvents">
                        No event yet. A new event starts as a draft, which nobody else sees until it is published.
                        <x-slot:action>
                            <x-permitted-action :when="$mayManage" label="New event" testid="newEventEmpty">
                                <a class="btn btn-primary" href="{{ route('admin.events.new') }}" data-mh-modal data-mh-page data-testid="newEventEmpty">New event</a>
                            </x-permitted-action>
                        </x-slot:action>
                    </x-empty>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" label="Pages of the events" />
            </div>
        @else
            <div class="card">
                <x-table label="Events" :headings="['Event', 'First meets', 'Location', 'Status', 'Who it is for', 'Registration']" data-testid="events">
                    @foreach ($events->items as $event)
                        <tr data-testid="eventRow">
                            <td>
                                <a href="{{ route('admin.events.show', ['eventId' => $event->id, ...$bar->from]) }}" data-testid="eventLink">{{ $event->title }}</a>
                                <div class="text-secondary small">{{ EventWords::type($event) }}</div>
                                @if ($event->runEndsOn !== null)
                                    <div class="text-secondary small" data-testid="runEnds">Its run ends on {{ EventWords::day($event->runEndsOn) }}</div>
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
                            <td><span class="badge {{ EventWords::stateBadge($event->state) }}">{{ EventWords::state($event->state) }}</span></td>
                            <td>{{ $event->private ? EventWords::PRIVATE : EventWords::audience($event->whoCanCome->audience) }}</td>
                            <td data-minor>{{ EventWords::registration($event->registration) }}</td>
                        </tr>
                    @endforeach
                </x-table>
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage"
                               :next="$events->nextCursor !== null ? route('admin.events.index', [...$kept, 'cursor' => $events->nextCursor]) : null" label="Pages of the events" />
            </div>
        @endif
    </x-list-bar.results>
</x-layouts.admin>
