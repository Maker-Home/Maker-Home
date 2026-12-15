{{--
    The second page that declares a closure (App\Services\Admin\Closures\ClosurePages, EVT-27): every
    published session in the period, $sessions, in the order of their start, each with its
    title, when it starts, how many are registered, and a choice of Keep, Cancel and
    Ask the instructor, the last offered only for a session with an instructor on record. Each starts at
    Keep, or as $draft carries it. Keep all, Cancel all and Ask all instructors draw the page again with
    every row set, keeping what was typed. Under the sessions, the card Announcement holds the
    announcement's fields (admin.announcements.fields) with no period of their own, as $draft carries them,
    and each transport in $transports, or $transportsRefused. $faults holds a refusal that names a session,
    which names it by its title, or the announcement, marked on its title, body and website choice and any
    other field of it said above. Continue goes on to the check. It is a step of a flow, so its form is a
    page of its own.
--}}
@use('App\ApiClient\ClosureSessionAction')
@use('App\Services\Admin\Closures\ClosurePages')
@use('App\Support\Admin\Closures\ClosureDraft')
@use('App\Support\Admin\Closures\ClosureWords')
@php($refusal = $faults->refusalFor(ClosurePages::FORM))
<x-layouts.admin title="Declare a closure">
    <x-page-header title="Declare a closure" :back="route('admin.closures.index')" back-label="Closures">Step 2 of 3: choose what happens to each session in the period. Keep leaves it as it is. Cancel cancels it and refunds everyone registered. Ask the instructor tells them about the closure and lets them ask to move the session or cancel it, which an admin then approves. Then write the announcement. Step 3 checks it all before it is declared.</x-page-header>
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal->withoutFields(ClosurePages::ANNOUNCEMENT_FIELDS)" />
    @endif
    <form method="post" action="{{ route('admin.closures.review') }}" data-testid="closureSessions" data-mh-page>
        @csrf
        @include('admin.closures.carried', ['draft' => $draft, 'withChoices' => false, 'withAnnouncement' => false])
        @if ($sessions === [])
            <div class="card">
                <x-empty icon="calendar-event" testid="noPeriodEvents">No sessions in this period</x-empty>
            </div>
        @else
            <div class="btn-list mb-3" data-testid="setAll">
                @foreach (ClosureWords::ALL as $choice => $label)
                    <x-button :name="ClosureDraft::ALL" :value="$choice" formaction="{{ route('admin.closures.sessions') }}">{{ $label }}</x-button>
                @endforeach
            </div>
            <div class="card">
                <x-table label="Sessions in this period" :headings="['Session', 'When', 'Registered', 'Choice']" data-testid="periodEvents">
                    @foreach ($sessions as $session)
                        @php($chosen = $draft->choiceFor($session->id()))
                        <tr data-testid="periodEvent">
                            <td>{{ $session->title() }}</td>
                            <td><x-moment :at="$session->session->startsAt" /></td>
                            <td>{{ $session->registered() ?? '—' }}</td>
                            <td>
                                <x-choices :name="ClosureDraft::CHOICES.'['.$session->id().']'" :id="'closureChoice-'.$session->id()" :label="$session->title()" hide-label
                                           :choices="array_filter(ClosureWords::CHOICES, static fn (string $choice): bool => $choice !== ClosureSessionAction::AskInstructor->value || $session->hasInstructor(), ARRAY_FILTER_USE_KEY)" :value="$chosen" />
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            </div>
        @endif
        <section class="card mt-3" aria-labelledby="closureAnnouncementTitle" data-testid="closureAnnouncement">
            <div class="card-header"><h2 class="card-title" id="closureAnnouncementTitle">Announcement</h2></div>
            <div class="card-body">
                @include('admin.announcements.fields', ['form' => ClosurePages::FORM, 'faultPrefix' => ClosurePages::ANNOUNCEMENT, 'typed' => $draft->announcement, 'period' => 'none',
                    'website' => $draft->announcement->websiteVisibility, 'transports' => $transports, 'transportsRefused' => $transportsRefused])
            </div>
        </section>
        <div class="btn-list mt-3">
            <x-button variant="primary" operation="declareClosure" testid="eventsContinue">Continue to step 3</x-button>
        </div>
    </form>
</x-layouts.admin>
