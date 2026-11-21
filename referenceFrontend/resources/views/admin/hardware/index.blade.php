{{--
    The Hardware page (App\Http\Controllers\Admin\Hardware\ListHardware): everything the organization has
    attached or placed, by name, each with its type, the types of credential it reads and its location in words; its status, the state the
    server worked out, with a dot, "In use until" the end of the tool session its key holds open, and when it was last seen ($now is the moment seen from); its version,
    the name and version of the software in it, or Unknown; its screen; and the demonstration it is in,
    with its title where the reference reader knows the name and when it ends, and a sentence that it
    lets nobody in until it ends.

    Add hardware leads, and each piece that is not retired offers Edit screen and to start or end a
    demonstration, each a form that opens in a modal, and Revoke and Delete, each an "are you sure" box.
    Each box carries the piece's version tag as the row read it (App\Support\Admin\RecordTags).
    Each is drawn disabled, with the kit's sentence, where $mayManage says the person lacks the permission
    to manage hardware. Set up is offered only where the server takes
    it, for a piece not set up or revoked; a piece that is set up says nothing of setting up, and where Set
    up is sent for one all the same, the server's refusal says to revoke it first. Move opens the form that
    locates a piece at a tool or an area. A piece whose location is out of service says so, with the
    reason. An area's steward is shown their own area's hardware alone. The card is a part of the page
    marked to be read again every $readAgain seconds (public/assets/parts.js); with script off a person
    reads the page again. Every press and every modal of the page redraws that part in place, and says what
    was done as a notice. The part reads itself again, so a refusal of a press on a piece's row is never
    drawn in it: it is said as the notice, which stays until it is closed, in the server's words with the
    piece's name in front (ListHardware::rowRefusal()), drawn at the top with script off. Add hardware and Set up stay pages: the answer of each shows a
    set-up code once, so Set up's form is marked as one whose answer shows a secret once, and it is never
    drawn into a part. $more says pieces were left unread. On a phone the table's rows stack.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\ApiClient\HardwareState')
@use('App\Http\Controllers\Admin\Hardware\ListHardware')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\ReaderDemonstrations')
<x-layouts.admin title="Hardware">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Hardware">
        Everything attached or placed here: readers, tablets, stations and screens.
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" label="Add hardware" testid="addHardware">
                <a class="btn btn-primary" href="{{ route('admin.hardware.new') }}" data-mh-modal data-mh-page data-testid="addHardware">Add hardware</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    @php($rowRefused = ListHardware::rowRefusal($faults, $hardware))
    @if ($rowRefused !== null)
        <x-refusal :refusal="$rowRefused" notice />
    @endif
    <div id="hardwareList" data-mh-part data-mh-read-again="{{ $readAgain }}">
        <x-card title="Hardware" id="hardwareTitle" flush testid="hardware">
            @if ($hardware === [])
                <x-empty testid="noHardware">
                    Nothing is attached or placed yet. Add a reader, then scan its set-up code at the reader.
                </x-empty>
            @else
                <x-table label="Hardware" :headings="['Name', 'Type', 'Reads', 'Location', 'Status', 'Version', 'Screen', 'Demonstration']" actions>
                    @foreach ($hardware as $piece)
                        @php($setUp = HardwareWords::hasWorkingKey($piece))
                        @php($retired = $piece->state === HardwareState::Retired)
                        @php($lastSeen = HardwareWords::lastSeen($piece, $now))
                        <tr data-testid="hardwareRow">
                            <td>{{ $piece->name }}</td>
                            <td>{{ HardwareWords::type($piece->type) }}</td>
                            <td data-testid="hardwareReads">{{ HardwareWords::reads($piece) }}</td>
                            <td data-testid="hardwareLocation">{{ HardwareWords::location($piece) }}</td>
                            <td data-testid="hardwareStatus">
                                <span @class(['badge', 'me-1', 'bg-success' => $piece->state === HardwareState::Online, 'bg-warning' => $piece->state === HardwareState::Offline, 'bg-secondary' => ! $setUp]) aria-hidden="true"></span>
                                {{ HardwareWords::status($piece) }}
                                @php($session = HardwareWords::session($piece, $moments->zone()))
                                @if ($session !== null)
                                    <div data-testid="hardwareSession">{{ $session }}</div>
                                @endif
                                @if (! $piece->inService)
                                    <div data-testid="hardwareOutOfService"><span class="badge bg-danger-lt">Out of service</span> {{ $piece->outOfServiceReason }}</div>
                                @endif
                                @if ($lastSeen !== null)
                                    <div class="form-hint" data-testid="hardwareLastSeen">{{ $lastSeen }}</div>
                                @endif
                                @if ($piece->setUpExpiresAt !== null)
                                    <div class="form-hint" data-testid="hardwareCodeWaits">A set-up code works until {{ $moments->show($piece->setUpExpiresAt) }}.</div>
                                @endif
                            </td>
                            <td data-testid="hardwareVersion">{{ HardwareWords::version($piece) }}</td>
                            <td data-testid="hardwareScreen">{{ HardwareWords::screen($piece) }}</td>
                            <td data-testid="hardwareDemonstration">
                                @if ($piece->demonstration === null)
                                    None
                                @else
                                    <span class="badge bg-danger-lt" data-testid="hardwareInDemonstration">In a demonstration</span>
                                    {{ ReaderDemonstrations::titleOf($piece->demonstration->name) }}, until {{ $moments->show($piece->demonstration->endsAt) }}.
                                    <div class="form-hint">It lets nobody in until the demonstration ends.</div>
                                @endif
                            </td>
                            <td>
                                @if (! $retired)
                                    @if (HardwareWords::mayBeSetUp($piece))
                                        <x-permitted-action :when="$mayManage" label="Set up" testid="setUpHardware" small>
                                            <form method="post" action="{{ route('admin.hardware.setUp', ['hardwareId' => $piece->id]) }}" class="d-inline" data-mh-shown-once>
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-primary" data-testid="setUpHardware">Set up</button>
                                            </form>
                                            <div class="form-hint">Scan the code at the reader, or type it on its set-up page. It works once, for ten minutes.</div>
                                        </x-permitted-action>
                                    @endif
                                    <x-permitted-action :when="$mayManage" label="Move" testid="moveHardware" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.move', ['hardwareId' => $piece->id]) }}" data-mh-modal data-mh-target="hardwareList" data-testid="moveHardware">Move</a>
                                    </x-permitted-action>
                                    <x-permitted-action :when="$mayManage" label="Reads" testid="setCredentialTypes" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.credentialTypes', ['hardwareId' => $piece->id]) }}" data-mh-modal data-mh-target="hardwareList" data-testid="setCredentialTypes">Reads</a>
                                    </x-permitted-action>
                                    <x-permitted-action :when="$mayManage" label="Edit screen" testid="editScreen" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.screen', ['hardwareId' => $piece->id]) }}" data-mh-modal data-mh-target="hardwareList" data-testid="editScreen">Edit screen</a>
                                    </x-permitted-action>
                                    @php($demonstrationLabel = $piece->demonstration === null ? 'Start a demonstration' : 'Edit the demonstration')
                                    <x-permitted-action :when="$mayManage" :label="$demonstrationLabel" testid="startDemonstration" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.demonstration', ['hardwareId' => $piece->id]) }}" data-mh-modal data-mh-target="hardwareList" data-testid="startDemonstration">{{ $demonstrationLabel }}</a>
                                    </x-permitted-action>
                                    @if ($piece->demonstration !== null)
                                        <x-permitted-action :when="$mayManage" label="End the demonstration" testid="endDemonstration" small>
                                            <x-confirm-action :id="'endDemonstration'.$loop->index" testid="endDemonstration" label="End the demonstration" :title="'End the demonstration on '.$piece->name.'?'" confirm="End it" method="delete" tone="primary" small target="hardwareList"
                                                              :action="route('admin.hardware.endDemonstration', ['hardwareId' => $piece->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Hardware\ListHardware::rowForm($piece->id), $piece->etag)">
                                                <p class="mb-0">It goes back to checking codes and letting people in as usual.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    @endif
                                    @if ($setUp)
                                        <x-permitted-action :when="$mayManage" label="Revoke" testid="revokeHardware" small>
                                            <x-confirm-action :id="'revoke'.$loop->index" testid="revokeHardware" label="Revoke" :title="'Revoke '.$piece->name.'?'" confirm="Revoke it" method="delete" small target="hardwareList"
                                                              :action="route('admin.hardware.revoke', ['hardwareId' => $piece->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Hardware\ListHardware::rowForm($piece->id), $piece->etag)">
                                                <p class="mb-0">It stops working immediately. Set it up again to bring it back. You may be asked to confirm it is you.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    @endif
                                    <x-permitted-action :when="$mayManage" label="Delete" testid="retireHardware" small>
                                        <x-confirm-action :id="'retire'.$loop->index" testid="retireHardware" label="Delete" :title="'Delete '.$piece->name.'?'" confirm="Delete it" method="delete" small target="hardwareList"
                                                          :action="route('admin.hardware.retire', ['hardwareId' => $piece->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Hardware\ListHardware::rowForm($piece->id), $piece->etag)">
                                            <p class="mb-0">It is kept in the history and can no longer be used. It stops working immediately. You may be asked to confirm it is you.</p>
                                        </x-confirm-action>
                                    </x-permitted-action>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            @if ($more)
                <div class="card-footer">
                    <p class="form-hint mb-0" data-testid="hardwareMore">There is more hardware than this page reads, so some may be missing.</p>
                </div>
            @endif
        </x-card>
    </div>
</x-layouts.admin>
