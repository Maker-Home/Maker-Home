{{--
    The Hardware page (App\Http\Controllers\Admin\Hardware\ListHardware): everything the organization has
    attached or placed, by name, each with its type, the types of credential it reads and its location in words; its status, the state the
    server worked out, with a dot that beats once each time a read of the list shows the piece seen since the
    list was drawn before (its row carries the moment it was last seen, data-mh-heartbeat, public/assets/parts.js), and is still otherwise, "In use until" the end of the tool session its key holds open, and when it was last seen ($now is the moment seen from); its key,
    by its name as a link to the key's page, with the networks it may be used from (App\Support\Admin\KeyNetworks), where the piece holds
    a working key the person may see; its version, the name and version of the software in it, or Unknown; its screen; and the demonstration it is in,
    with its title where the reference reader knows the name and when it ends, and a sentence that it
    lets nobody in until it ends.

    Add hardware leads, a form that opens in a modal, and each piece that is not retired offers Move, Reads,
    Edit screen and to start or end a demonstration, each a form that opens in a modal, and Delete, an "are
    you sure" box that carries the piece's version tag as the row read it (App\Support\Admin\RecordTags).
    Each is drawn disabled, with the kit's sentence, where $mayManage says the person lacks the permission
    to manage hardware. A piece that holds no working key, not set up or revoked, offers Set up, an "are you
    sure" box that makes its key; a piece that holds one offers Replace key, another such box, and Revoke
    key, which opens the box that reads the key for its tag. Set up is drawn disabled with the kit's
    sentence without $mayManage, with its own words without $mayManageKeys, the permission to manage API
    keys, and with "Set the building network first" while $buildingNetworkEmpty; Replace key and Revoke key
    with their own words without $mayManageKeys, or where the person may not see the piece's key. Set up's
    and Replace key's answers show the key once, so each is a page of its own (data-mh-page) and never
    drawn into a part. Move opens the form that locates a piece at a tool or an area. A piece whose
    location is out of service says so, with the reason. An area's steward is shown their own area's
    hardware alone. The card is a part of the page marked to be read again every $readAgain seconds
    (public/assets/parts.js); with script off a person reads the page again. Every other press and every
    modal of the page redraws that part in place, and says what was done as a notice. The part reads itself
    again, so a refusal of a press on a piece's row is never drawn in it: it is said as the notice, which
    stays until it is closed, in the server's words with the piece's name in front
    (ListHardware::rowRefusal()), drawn at the top with script off. $more says pieces were left unread. On
    a phone the table's rows stack.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\ApiClient\HardwareState')
@use('App\Http\Controllers\Admin\Hardware\ListHardware')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\KeyNetworks')
@use('App\Support\Admin\ReaderDemonstrations')
<x-layouts.admin title="Hardware">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Hardware">
        Everything attached or placed here: readers, tablets, stations and screens.
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" label="Add hardware" testid="addHardware">
                <a class="btn btn-primary" href="{{ route('admin.hardware.new') }}" data-mh-modal data-mh-target="hardwareList" data-testid="addHardware">Add hardware</a>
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
                    Nothing is attached or placed yet. Add a reader, then set it up to give it its key.
                </x-empty>
            @else
                <x-table label="Hardware" :headings="['Name', 'Type', 'Reads', 'Location', 'Status', 'Key', 'Version', 'Screen', 'Demonstration']" actions>
                    @foreach ($hardware as $piece)
                        @php($setUp = HardwareWords::hasWorkingKey($piece))
                        @php($retired = $piece->state === HardwareState::Retired)
                        @php($lastSeen = HardwareWords::lastSeen($piece, $now))
                        <tr data-testid="hardwareRow" data-mh-heartbeat="{{ $piece->id }}" data-mh-heartbeat-at="{{ $piece->lastSeenAt?->getTimestamp() }}">
                            <td>{{ $piece->name }}</td>
                            <td>{{ HardwareWords::type($piece->type) }}</td>
                            <td data-testid="hardwareReads">{{ HardwareWords::reads($piece) }}</td>
                            <td data-testid="hardwareLocation">{{ HardwareWords::location($piece) }}</td>
                            <td data-testid="hardwareStatus">
                                <span @class(['badge', 'me-1', 'mh-heartbeat-mark', 'bg-success' => $piece->state === HardwareState::Online, 'bg-warning' => $piece->state === HardwareState::Offline, 'bg-secondary' => ! $setUp]) aria-hidden="true"></span>
                                {{ HardwareWords::status($piece) }}
                                @php($session = HardwareWords::session($piece, $moments->zone()))
                                @if ($session !== null)
                                    <div data-testid="hardwareSession">{{ $session }}</div>
                                @endif
                                @if ($piece->unlockedUntil !== null)
                                    <div><span class="badge bg-warning-lt" data-testid="hardwareUnlocked">{{ \App\Support\Admin\AccessRecordWords::unlockedUntil($piece->unlockedUntil, $moments->zone()) }}</span></div>
                                @endif
                                @if (! $piece->inService)
                                    <div data-testid="hardwareOutOfService"><span class="badge bg-danger-lt">Out of service</span> {{ $piece->outOfServiceReason }}</div>
                                @endif
                                @if ($lastSeen !== null)
                                    <div class="form-hint" data-testid="hardwareLastSeen">{{ $lastSeen }}</div>
                                @endif
                            </td>
                            <td data-testid="hardwareKey">
                                @if ($piece->key !== null)
                                    <a href="{{ route('admin.keys.show', ['integrationKeyId' => $piece->key->id]) }}" data-testid="hardwareKeyName">{{ $piece->key->name }}</a>
                                    <div class="form-hint" data-testid="hardwareKeyNetworks">{{ KeyNetworks::of($piece->key->allowedNetworks)->words() }}</div>
                                @elseif ($setUp)
                                    Set up
                                @else
                                    None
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
                                            <x-permitted-action :when="$mayManageKeys" label="Set up" testid="setUpHardware" small :words="ListHardware::MAKE_KEYS_NOT_HELD">
                                                <x-permitted-action :when="! $buildingNetworkEmpty" label="Set up" testid="setUpHardware" small :words="ListHardware::NO_BUILDING_NETWORK">
                                                    <x-confirm-action :id="'setUp'.$loop->index" testid="setUpHardware" label="Set up" :title="'Set up '.$piece->name.'?'" confirm="Set up" tone="primary" small page
                                                                      :action="route('admin.hardware.setUp', ['hardwareId' => $piece->id])">
                                                        <p class="mb-0">Its key is shown once, as text and as a QR code. You may be asked to confirm it is you.</p>
                                                    </x-confirm-action>
                                                </x-permitted-action>
                                            </x-permitted-action>
                                        </x-permitted-action>
                                    @endif
                                    @if ($setUp && $piece->key !== null)
                                        <x-permitted-action :when="$mayManageKeys" label="Replace key" testid="replaceHardwareKey" small :words="ListHardware::MANAGE_KEYS_NOT_HELD">
                                            <x-confirm-action :id="'replaceKey'.$loop->index" testid="replaceHardwareKey" label="Replace key" :title="'Set up '.$piece->name.' again?'" confirm="Replace key" tone="primary" small page
                                                              :action="route('admin.hardware.replaceKey', ['hardwareId' => $piece->id, 'integrationKeyId' => $piece->key->id])">
                                                <p class="mb-0">Its key gets a new value, shown once as text and as a QR code. The old value stops working at once. You may be asked to confirm it is you.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                        <x-permitted-action :when="$mayManageKeys" label="Revoke key" testid="revokeHardwareKey" small :words="ListHardware::MANAGE_KEYS_NOT_HELD">
                                            <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.hardware.revokeKey', ['hardwareId' => $piece->id, 'integrationKeyId' => $piece->key->id]) }}" data-mh-modal data-mh-target="hardwareList" data-testid="revokeHardwareKey">Revoke key</a>
                                        </x-permitted-action>
                                    @elseif ($setUp)
                                        {{-- The person may not see the piece's key, so its presses name no key and cannot be pressed. --}}
                                        <x-permitted-action :when="false" label="Replace key" testid="replaceHardwareKey" small :words="ListHardware::MANAGE_KEYS_NOT_HELD" />
                                        <x-permitted-action :when="false" label="Revoke key" testid="revokeHardwareKey" small :words="ListHardware::MANAGE_KEYS_NOT_HELD" />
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
