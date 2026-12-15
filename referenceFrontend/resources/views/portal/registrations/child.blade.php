{{--
    A guardian's page of their child's registrations (App\Http\Controllers\Portal\Registrations\ShowChildRegistrations,
    POR-8, EVT-22), titled "{child}'s registrations" ($title), back to the child's page. One part, the
    registrations of the page of the list read ($list, ShowChildRegistrations::LIST): first those of the
    page coming up ($coming), each with when it starts, the documents its class's program carries that the
    server gives (portal.documents.carried), and, while the server names anything still to sign for the
    child (the registration's `toSign`), "Still to sign:" with each by its title and Sign for {child},
    a link to the guardian's page that signs it (portal.documents.stillToSign), how it stands and what it
    rests on, drawn only where
    the page holds one; then the past and canceled ones ($earlier), each a row of
    portal.registrations.earlierRow, with Appeal under a no-show while it may be appealed, opening the
    appeal's form in the modal with the way back to this page ($appealCarried), or the appeal's status, and
    Acknowledge on the warning of a missed class ($acknowledge), and, on one under way whose `toSign` the
    server answers with anything ($signs), "Still to sign:" with Sign for {child} ($signWords); then the pager. A refusal of the list is
    drawn in the server's words ($refused). Every press redraws the part in place (public/assets/parts.js).
    Over the part stands the list's bar (<x-list-bar>, $bar, App\Http\Controllers\Portal\Registrations\RegistrationsList):
    Attendance and Sort, sent by its Apply, then Clear all, which with the pager redraw the bar and the part in
    place ($kept, the list's fields but the child, whom the path names).
    Nothing of cancel, a new pass or the calendar feed is drawn: they are the child's own.
--}}
@use('App\Http\Controllers\Portal\Registrations\RegistrationsReader')
@use('App\Http\Controllers\Portal\Registrations\ShowChildRegistrations')
@use('App\Http\Controllers\Public\Sessions\MemberSide')
<x-layouts.portal :title="$title">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" :back="route('portal.profile.child', ['personId' => $child->id])" :back-label="$child->name" />
    <x-list-bar :bar="$bar" :label="$title" class="mb-3" />
    <x-list-bar.results>
        <div id="{{ \App\Http\Controllers\Portal\Registrations\ShowChildRegistrations::LIST }}" data-mh-part>
            @if ($refused !== null)
                <x-card title="Registrations" id="childRegistrationsTitle" testid="childRegistrationsRefused">
                    <x-refusal :refusal="$refused" />
                </x-card>
            @else
                @if ($coming !== [])
                    <x-card title="Upcoming" id="childComingTitle" testid="childComing" class="mb-3" flush>
                        <ul class="list-group list-group-flush">
                            @foreach ($coming as $row)
                                <li class="list-group-item" data-testid="childComingRegistration">
                                    <p class="mb-1"><a class="fw-bold" href="{{ $row['href'] }}">{{ $row['title'] }}</a></p>
                                    @if ($row['when'] !== '')
                                        <p class="mb-2 text-secondary">{{ $row['when'] }}</p>
                                    @endif
                                    @if ($row['bringing'] !== null)
                                        <p class="mb-2">{{ $row['bringing'] }}</p>
                                    @endif
                                    @include('portal.documents.carried', ['documents' => $row['documents'], 'programLinks' => $row['programLinks'], 'links' => $row['links'], 'testid' => 'registrationDocuments'])
                                    @include('portal.documents.stillToSign', ['toSign' => $row['toSign'], 'testid' => 'childStillToSign'])
                                    @include('portal.registrations.onItsWay', ['restsOn' => $row['restsOn'], 'linked' => $row['linked']])
                                    @if ($row['paying'])
                                        <p class="mb-0">{{ MemberSide::PAYING_WORDS }}</p>
                                    @else
                                        <p class="mb-2"><x-status tone="success">{{ RegistrationsReader::stateWords(\App\ApiClient\RegistrationState::Confirmed) }}</x-status></p>
                                        @if ($row['messageOpen'])
                                            <p class="mb-2"><x-button small :href="route('portal.registrations.messages', ['registrationId' => $row['registrationId']])" modal :target="\App\Http\Controllers\Portal\Registrations\ShowChildRegistrations::LIST" testid="messageInstructor">{{ \App\Support\Portal\MessageThread::button($row['messageCount']) }}</x-button></p>
                                        @else
                                            @include('portal.registrations.messagesClosed', ['open' => false, 'until' => $row['messagesUntil']])
                                        @endif
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </x-card>
                @endif
                <x-card title="Past and canceled" id="childEarlierTitle" testid="childEarlier" flush>
                    @if ($earlier === [])
                        <div class="card-body"><x-empty icon="calendar-event" testid="childNothingEarlier">{{ $filtered ? 'Nothing in this list.' : 'Nothing yet.' }}</x-empty></div>
                    @else
                        <x-table label="Past and canceled registrations" :headings="['Session', 'Who', 'Status', 'Registered']">
                            @foreach ($earlier as $registration)
                                @include('portal.registrations.earlierRow', ['passKeys' => [], 'passSent' => null])
                            @endforeach
                        </x-table>
                    @endif
                    <x-pager :list="$listPage" :target="\App\Support\Admin\Lists\ListBar::TARGET" :cursor="$nextCursor" :filters="array_keys($kept)" :label="'More of '.$child->name.'\'s registrations'" footer />
                </x-card>
            @endif
        </div>
    </x-list-bar.results>
</x-layouts.portal>
