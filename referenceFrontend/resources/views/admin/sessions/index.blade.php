{{--
    The list of sessions (App\Http\Controllers\Admin\Sessions\ListSessions, ADM-1, W-39, W-54): $sessions is a page
    of listSessions, drafts and private ones among them, by start. Over it stands the list's
    bar (<x-list-bar>, $bar), drawn from what the list declares (App\Http\Controllers\Admin\Sessions\SessionList):
    Views, with the built-in views and the saved views of the list's report; then one form with Status,
    Category and Meets, the rest (Registration among them) under Add filter, sent by its one Apply; then Clear all. A refusal of a
    saved view's form is shown above the bar. $filtered says whether a
    filter is set, and $kept and $cursor are the address's filters and page, for the pager. New session and
    Book an area open their form in a modal, and are drawn disabled where the person may
    not call createSession; each saves into the new session's page, so it is a page of its own. Posting defaults
    opens where each place posts a class and a session by default (EVT-38) in a modal, drawn
    disabled where the person may not call setSessionPublisherDefaults, and its save redraws the list's results under it. Each row names the session, which leads to its page carrying the list's address ($bar->from), so
    that page steps through this list. Its status reads Ended, muted, for a published session that has
    ended, and beside a draft's or a private one's state. The Registration column is drawn only where the
    rows of the page do not all read the same; the Registration filter, under Add filter, narrows the list
    to one. A table that stacks on a phone. The run, set only by a session's
    All sessions of the run (ManagedSessionList::RUN), is drawn above the bar as "One run" with Remove filter, a part
    of its own (ListBar::ELSEWHERE) whose link draws the list again in place.
--}}
@use('App\Support\Admin\Sessions\SessionWords')
@php
    $firstPage = $cursor !== null ? route('admin.sessions.index', $kept) : null;
    $registrations = array_unique(array_map(static fn ($session): string => SessionWords::registration($session->registration), $sessions->items));
    $registrationShown = count($registrations) > 1;
@endphp
<x-layouts.admin title="Sessions">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Sessions">
        Every session, drafts and private uses of an area among them, by when each first meets.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.sessions.new')" testid="newEvent" operation="createSession">New session</x-button>
            <x-button :href="route('admin.sessions.new', ['hold' => '1'])" testid="bookArea" operation="createSession">Book an area</x-button>
            <x-permitted-action operation="setSessionPublisherDefaults" :label="\App\Support\Admin\Sessions\ListingWords::DEFAULTS" testid="postingDefaults">
                <x-button :href="route('admin.sessions.postingDefaults')" modal :target="\App\Support\Admin\Lists\ListBar::RESULTS" testid="postingDefaults">{{ \App\Support\Admin\Sessions\ListingWords::DEFAULTS }}</x-button>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>

    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])

    <div id="{{ \App\Support\Admin\Lists\ListBar::ELSEWHERE }}" data-mh-part>
        @foreach ($bar->setElsewhere as $run)
            <p class="mb-3" data-testid="oneRun"><span class="badge bg-secondary-lt">One run</span> <a href="{{ $run->clear }}" data-mh-target="listElsewhere listBar listResults" data-testid="removeRun">Remove filter</a></p>
        @endforeach
    </div>

    <x-list-bar :bar="$bar" label="Sessions" class="mb-3" />

    <x-list-bar.results>
        @if ($sessions->items === [])
            <div class="card">
                @if ($filtered)
                    <x-empty icon="calendar-event" testid="noEventsMatch">
                        No results.
                        <x-slot:action><x-button :href="route('admin.sessions.index')" :target="\App\Support\Admin\Lists\ListBar::TARGET">Show every session</x-button></x-slot:action>
                    </x-empty>
                @else
                    <x-empty icon="calendar-event" testid="noEvents">
                        No session yet. A new session starts as a draft, which nobody else sees until it is published.
                        <x-slot:action>
                            <x-button variant="primary" :href="route('admin.sessions.new')" testid="newEventEmpty" operation="createSession">New session</x-button>
                        </x-slot:action>
                    </x-empty>
                @endif
                <x-pager :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage" label="Pages of the sessions" />
            </div>
        @else
            <div class="card">
                <x-table label="Sessions" :headings="['Session', 'First meets', 'Location', 'Status', 'Who it is for', ...($registrationShown ? ['Registration'] : [])]" data-testid="events">
                    @foreach ($sessions->items as $session)
                        <tr data-testid="eventRow">
                            <td>
                                <a href="{{ route('admin.sessions.show', ['sessionId' => $session->id, ...$bar->from]) }}" data-testid="eventLink">{{ $session->title }}</a>
                                <div class="text-secondary small">{{ SessionWords::type($session) }}</div>
                                @if ($session->runEndsOn !== null)
                                    <div class="text-secondary small" data-testid="runEnds">Its run ends on {{ SessionWords::day($session->runEndsOn) }}</div>
                                @endif
                            </td>
                            <td>
                                <x-moment :at="$session->startsAt" />
                            </td>
                            <td>{{ SessionWords::place($session->place) }}</td>
                            <td data-testid="eventStatus">
                                @if ($session->over === true && $session->state === \App\ApiClient\SessionState::Published)
                                    <x-status tone="neutral">{{ SessionWords::ENDED }}</x-status>
                                @else
                                    <x-status :tone="SessionWords::stateTone($session->state)">{{ SessionWords::state($session->state) }}</x-status>
                                    @if ($session->over === true && $session->state !== \App\ApiClient\SessionState::Canceled)
                                        <span class="text-secondary small">{{ SessionWords::ENDED }}</span>
                                    @endif
                                @endif
                            </td>
                            <td>{{ $session->private ? SessionWords::PRIVATE : SessionWords::audience($session->whoCanCome->audience) }}</td>
                            @if ($registrationShown)
                                <td data-minor>{{ SessionWords::registration($session->registration) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </x-table>
                <x-pager :list="$sessions" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage"
                               :previous="$sessions->previousCursor !== null ? route('admin.sessions.index', [...$kept, 'cursor' => $sessions->previousCursor]) : null"
                               :next="$sessions->nextCursor !== null ? route('admin.sessions.index', [...$kept, 'cursor' => $sessions->nextCursor]) : null" label="Pages of the sessions" />
            </div>
        @endif
    </x-list-bar.results>
</x-layouts.admin>
