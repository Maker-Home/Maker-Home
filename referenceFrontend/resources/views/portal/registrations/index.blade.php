{{--
    The person's page of their registrations (App\Http\Controllers\Portal\Registrations\ShowRegistrations,
    POR-8): first what is coming up ($coming), each with when and where, the documents its class's program
    carries that the server gives, each linked by its title with "Sign it before the class", or "Sign it"
    once it has started, beside each the server names as still theirs to sign (portal.documents.carried),
    and while anything is left the line "Still to sign:" with each and its Sign it
    (portal.documents.stillToSign), Store items where the session lists any (portal.registrations.storeItems,
    EVT-45), how it stands, Edit option where the session offers several options, which
    opens App\Http\Controllers\Portal\Registrations\ShowChangePricingLevel in the modal and redraws the list when
    it closes, or the same press drawn disabled with why it cannot be changed now (EVT-44), and "Cancel my
    registration" behind an "are you sure" box (<x-confirm-action>) that says first what canceling now
    gives back, or, where the server says it may be canceled no more, that it is too late and no cancel, Message the instructor first of a confirmed one's buttons where
    the server says its person may write (portal.registrations.messagesClosed, EVT-46),
    or, while the payment goes through, that sentence and no cancel; then the past and
    canceled ones ($earlier), a page at a time, each leading to its session, under the list's bar (<x-list-bar>,
    $bar, App\Http\Controllers\Portal\Registrations\RegistrationsList): Attendance and Sort, sent by its Apply,
    then Clear all, which with the pager redraw the bar and that list in place ($kept, the list's fields). A part the server refused says
    so in its words ($comingRefused, $earlierRefused); a refusal of a cancel is drawn above the list. Under
    each past registration's state, where it answers them, "Checked in" with the time, "Completed" and
    "No-show" (App\Support\Portal\AttendanceWords). Under "Canceled", where money paid for it is not
    refunded yet, how much, and that the treasurer will refund it (RegistrationsReader::refundOwedWords()). Each registration says what it rests on and what
    depends on it (portal.registrations.onItsWay, from each row as the server lists it), and a cancel box whose registration
    others are linked to warns that it cancels them too ($linked, by id: portal.registrations.cancelLinked).
    $cancelKeys holds the idempotency key each cancel box carries, its own, by the registration's id. Between the two, where the person stands on a
    waiting list, the part "Waiting lists" (portal.registrations.waitlists). Then the card "Your calendar"
    (portal.registrations.calendarFeed), with $madeAddress where an address was just made. Under the head,
    for a guardian, the line "Your children's registrations" with a link to each child's ($children).
    Each past and canceled one is a row of portal.registrations.earlierRow. Under a past no-show's state, Appeal where $appeals offers it, which opens the appeal's form in the modal and redraws
    the past and canceled ones when it closes (ShowRegistrations::EARLIER), or the appeal's status in words
    once one is on file (EVT-22). On a registration not canceled that the server says has a working class
    pass, Send a new pass (portal.registrations.newPass, EVT-33), with $passKeys and $passSent; the pass
    of a registration coming up is known from the list of every registration on the page drawn.

    A cancel acts in place (public/assets/parts.js): its box names what is coming up and the past and
    canceled ones, the parts ShowRegistrations::CANCELED, and its refusal is drawn at the top of what is
    coming up.
--}}
@use('App\Http\Controllers\Portal\Registrations\CancelRegistration')
@use('App\Http\Controllers\Portal\Registrations\RegistrationsReader')
@use('App\Http\Controllers\Portal\Registrations\ShowRegistrations')
@use('App\Http\Controllers\Public\Sessions\MemberSide')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\OnItsWayWords')
<x-layouts.portal :title="ShowRegistrations::TITLE">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ShowRegistrations::TITLE" />
    @if ($children !== [])
        <p class="mb-3" data-testid="childrenRegistrations">Your children's registrations:
            @foreach ($children as $child)<a href="{{ route('portal.profile.child.registrations', ['personId' => $child->id]) }}" data-testid="childRegistrationsLink">{{ $child->name }}</a>@if (! $loop->last), @endif @endforeach
        </p>
    @endif

    <x-card title="Upcoming" id="comingTitle" part="comingList" testid="comingRegistrations" class="mb-3" flush>
        @if (CancelRegistration::refusalOf($faults) !== null)
            <div class="card-body pb-0" data-testid="cancelRefused"><x-refusal :refusal="CancelRegistration::refusalOf($faults)" /></div>
        @endif
        @if ($comingRefused !== null)
            <div class="card-body"><x-refusal :refusal="$comingRefused" /></div>
        @elseif ($coming === [])
            <div class="card-body">
                <x-empty icon="calendar-event" testid="nothingComing">
                    You are not registered for anything upcoming.
                    <x-slot:action><x-button :href="route('portal.home')">Classes and events</x-button></x-slot:action>
                </x-empty>
            </div>
        @else
            <ul class="list-group list-group-flush">
                @foreach ($coming as $row)
                    <li class="list-group-item" data-testid="comingRegistration">
                        <p class="mb-1"><a class="fw-bold" href="{{ $row['href'] }}">{{ $row['title'] }}</a>@if (($row['level'] ?? null) !== null) <span class="text-secondary" data-testid="registrationLevel">· {{ $row['level'] }}</span>@endif</p>
                        <p class="mb-2 text-secondary">{{ $row['where'] !== null && $row['where'] !== '' ? $row['when'].' · '.$row['where'] : $row['when'] }}</p>
                        @include('portal.documents.carried', ['documents' => $row['documents'], 'programLinks' => $row['programLinks'], 'links' => $row['links'], 'toSign' => $row['toSign'], 'started' => $row['started'], 'testid' => 'registrationDocuments'])
                        @include('portal.documents.stillToSign', ['toSign' => $row['toSign'], 'testid' => 'registrationStillToSign'])
                        @include('portal.registrations.storeItems', ['programId' => $row['programId'], 'itemIds' => $row['itemIds']])
                        @if (($bringing[$row['registrationId']] ?? null) !== null)
                            <p class="mb-2" data-testid="comingBringing">{{ $bringing[$row['registrationId']] }}</p>
                        @endif
                        @include('portal.registrations.onItsWay', ['restsOn' => $row['restsOn'], 'linked' => $row['linked']])
                        @if ($row['paying'])
                            <p class="mb-0" data-testid="comingPaying">{{ MemberSide::PAYING_WORDS }}</p>
                        @else
                            <p class="mb-2"><x-status tone="success">{{ RegistrationsReader::stateWords(\App\ApiClient\RegistrationState::Confirmed) }}</x-status></p>
                            @if ($row['messageOpen'])
                                <p class="mb-2"><x-button small :href="route('portal.registrations.messages', ['registrationId' => $row['registrationId']])" modal target="comingList earlierList" testid="messageInstructor">{{ \App\Support\Portal\MessageThread::button($row['messageCount']) }}</x-button></p>
                            @else
                                @include('portal.registrations.messagesClosed', ['open' => false, 'until' => $row['messagesUntil']])
                            @endif
                            @if (($row['level'] ?? null) !== null)
                                <p class="mb-2">
                                    @if ($row['levelChangeOpen'])
                                        <x-button small :href="route('portal.registrations.option', ['registrationId' => $row['registrationId']])" modal target="comingList earlierList" testid="changeOption">Edit option</x-button>
                                    @else
                                        <x-permitted-action :when="false" label="Edit option" testid="changeOption" :words="$row['levelChangeWords']" />
                                    @endif
                                </p>
                            @endif
                            @if (! $row['cancelable'])
                                <p class="mb-0" data-testid="comingTooLate">{{ MemberSide::TOO_LATE_WORDS }}</p>
                            @else
                                @php($rowLinked = $linked[$row['registrationId']] ?? ['linked' => [], 'refused' => false])
                                <x-confirm-action :id="'cancel'.$row['registrationId']" testid="cancelBox" label="Cancel my registration" :title="'Cancel your registration for '.$row['title'].'?'"
                                                  :confirm="$rowLinked['linked'] === [] ? 'Cancel my registration' : OnItsWayWords::button($rowLinked['linked'])" keep-label="Keep my registration" small
                                                  :action="route('portal.registrations.cancel', ['registrationId' => $row['registrationId']])" :open="$rowLinked['refused']"
                                                  :target="\App\Http\Controllers\Portal\Registrations\ShowRegistrations::CANCELED"
                                                  :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Portal\Registrations\CancelRegistration::form($row['registrationId']), $row['registrationTag'])">
                                    <x-slot:fields>
                                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $cancelKeys[$row['registrationId']] ?? '' }}">
                                    </x-slot:fields>
                                    <p class="mb-0" data-testid="givenBack">{{ $row['givenBack'] }}</p>
                                    @include('portal.registrations.cancelLinked', ['linked' => $rowLinked['linked']])
                                </x-confirm-action>
                            @endif
                        @endif
                        @include('portal.registrations.newPass', ['registrationId' => $row['registrationId']])
                    </li>
                @endforeach
            </ul>
        @endif
    </x-card>

    @include('portal.registrations.waitlists')

    <x-list-bar :bar="$bar" label="Past and canceled" class="mb-3" />
    <x-list-bar.results>
        <x-card title="Past and canceled" id="earlierTitle" part="earlierList" testid="earlierRegistrations" flush>
        <x-kept-line :of="\App\Http\Controllers\Portal\Registrations\Cancellations::REFUNDED" card testid="refunded" />
            @if ($earlierRefused !== null)
                <div class="card-body"><x-refusal :refusal="$earlierRefused" /></div>
            @elseif ($earlier === [])
                <div class="card-body"><x-empty icon="calendar-event" testid="nothingEarlier">{{ $filtered ? 'Nothing in this list.' : 'Nothing yet.' }}</x-empty></div>
            @else
                <x-table label="Past and canceled registrations" :headings="['Session', 'Who', 'Status', 'Registered']">
                    @foreach ($earlier as $registration)
                        @include('portal.registrations.earlierRow', ['appealCarried' => [], 'acknowledge' => []])
                    @endforeach
                </x-table>
            @endif
            @if ($earlierRefused === null)
                <x-pager :list="$listPage" :target="\App\Support\Admin\Lists\ListBar::TARGET" :cursor="$nextCursor" :filters="array_keys($kept)" label="More of your registrations" footer />
            @endif
        </x-card>
    </x-list-bar.results>

    @include('portal.registrations.calendarFeed')
</x-layouts.portal>
