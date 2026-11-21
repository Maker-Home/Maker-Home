{{--
    A guardian's page of their child's registrations (App\Http\Controllers\Portal\Registrations\ShowChildRegistrations,
    POR-8, EVT-22), titled "{child}'s registrations" ($title), back to the child's page. One part, the
    registrations of the page of the list read ($list, ShowChildRegistrations::LIST): first those of the
    page coming up ($coming), each with when it starts, the documents its class's course carries that the
    server gives (portal.documents.carried), with no mark of what is left to sign, since the server
    names nothing of the child's still to sign there, how it stands and what it rests on, drawn only where
    the page holds one; then the past and canceled ones ($earlier), each a row of
    portal.registrations.earlierRow, with Appeal under a no-show while it may be appealed, opening the
    appeal's form in the modal with the way back to this page ($appealCarried), or the appeal's status, and
    Acknowledge on the warning of a missed class ($acknowledge); then the pager. A refusal of the list is
    drawn in the server's words ($refused). Every press redraws the part in place (public/assets/parts.js).
    Nothing of cancel, a new pass or the calendar feed is drawn: they are the child's own.
--}}
@use('App\Http\Controllers\Portal\Registrations\RegistrationsReader')
@use('App\Http\Controllers\Portal\Registrations\ShowChildRegistrations')
@use('App\Http\Controllers\Public\Events\MemberSide')
<x-layouts.portal :title="$title">
    <x-page-header :title="$title" :back="route('portal.profile.child', ['personId' => $child->id])" :back-label="$child->name" />
    @include('admin.shared.done')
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
                                @include('portal.documents.carried', ['documents' => $row['documents'], 'testid' => 'registrationDocuments'])
                                @include('portal.registrations.onItsWay', ['restsOn' => $row['restsOn'], 'heldUp' => $row['heldUp']])
                                @if ($row['paying'])
                                    <p class="mb-0">{{ MemberSide::PAYING_WORDS }}</p>
                                @else
                                    <p class="mb-0"><span class="badge bg-success-lt">{{ RegistrationsReader::stateWords(\App\ApiClient\RegistrationState::Confirmed) }}</span></p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </x-card>
            @endif
            <x-card title="Past and canceled" id="childEarlierTitle" testid="childEarlier" flush>
                @if ($earlier === [])
                    <div class="card-body"><x-empty icon="calendar-event" testid="childNothingEarlier">Nothing yet.</x-empty></div>
                @else
                    <x-table label="Past and canceled registrations" :headings="['Event', 'Who', 'Status', 'Registered']">
                        @foreach ($earlier as $registration)
                            @include('portal.registrations.earlierRow', ['passKeys' => [], 'passSent' => null])
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="ShowChildRegistrations::LIST" :cursor="$nextCursor" :label="'More of '.$child->name.'\'s registrations'" footer />
            </x-card>
        @endif
    </div>
</x-layouts.portal>
