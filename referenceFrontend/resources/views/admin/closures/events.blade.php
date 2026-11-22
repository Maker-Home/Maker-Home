{{--
    The second page that declares a closure (App\Services\Admin\Closures\ClosurePages, EVT-27): every
    published event with a meeting in the period, $events, in the order of their start, each with its
    title, when it first meets in the period, how many are registered, and a choice of Keep, Cancel and
    Ask the instructor, the last offered only for an event with an instructor on record. Each starts at
    Keep, or as $draft carries it. Keep all, Cancel all and Ask all instructors draw the page again with
    every row set, keeping what was typed. Under the events, the card Announcement holds the
    announcement's fields (admin.announcements.fields) with no period of their own, as $draft carries them,
    and each transport in $transports, or $transportsRefused. $faults holds a refusal that names an event,
    which names it by its title, or the announcement, marked on its title, body and website choice and any
    other field of it said above. Continue goes on to the check. It is a step of a flow, so its form is a
    page of its own.
--}}
@use('App\ApiClient\ClosureEventAction')
@use('App\Services\Admin\Closures\ClosurePages')
@use('App\Support\Admin\Closures\ClosureDraft')
@use('App\Support\Admin\Closures\ClosureWords')
@php($refusal = $faults->refusalFor(ClosurePages::FORM))
<x-layouts.admin title="Declare a closure">
    <x-page-header title="Declare a closure" :back="route('admin.closures.index')" back-label="Closures" />
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal->withoutFields(ClosurePages::ANNOUNCEMENT_FIELDS)" />
    @endif
    <form method="post" action="{{ route('admin.closures.review') }}" data-testid="closureEvents" data-mh-page>
        @csrf
        @include('admin.closures.carried', ['draft' => $draft, 'withChoices' => false, 'withAnnouncement' => false])
        @if ($events === [])
            <div class="card">
                <x-empty icon="calendar-event" testid="noPeriodEvents">No events in this period</x-empty>
            </div>
        @else
            <div class="btn-list mb-3" data-testid="setAll">
                @foreach (ClosureWords::ALL as $choice => $label)
                    <button type="submit" class="btn btn-outline-secondary" name="{{ ClosureDraft::ALL }}" value="{{ $choice }}" formaction="{{ route('admin.closures.events') }}">{{ $label }}</button>
                @endforeach
            </div>
            <div class="card">
                <x-table label="Events in this period" :headings="['Event', 'When', 'Registered', 'Choice']" data-testid="periodEvents">
                    @foreach ($events as $event)
                        @php($chosen = $draft->choiceFor($event->id()))
                        <tr data-testid="periodEvent">
                            <td>{{ $event->title() }}</td>
                            <td><x-moment :at="$event->meeting->startsAt" /></td>
                            <td>{{ $event->registered() ?? '—' }}</td>
                            <td>
                                <fieldset>
                                    <legend class="visually-hidden">{{ $event->title() }}</legend>
                                    @foreach (ClosureWords::CHOICES as $choice => $label)
                                        @if ($choice !== ClosureEventAction::AskInstructor->value || $event->hasInstructor())
                                            <label class="form-check form-check-inline mb-0">
                                                <input class="form-check-input" type="radio" name="{{ ClosureDraft::CHOICES }}[{{ $event->id() }}]" value="{{ $choice }}" @checked($chosen === $choice)>
                                                <span class="form-check-label">{{ $label }}</span>
                                            </label>
                                        @endif
                                    @endforeach
                                </fieldset>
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
            <button type="submit" class="btn btn-primary">Continue</button>
        </div>
    </form>
</x-layouts.admin>
