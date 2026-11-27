{{--
    The Hardware page (App\Http\Controllers\Admin\Hardware\ListHardware): everything the organization has
    attached or placed, by name, each with its type, the types of credential it reads and its location in words; its status, the state the
    server worked out, with a dot that beats once each time a read of the list shows the piece seen since the
    list was drawn before (its row carries the moment it was last seen, data-mh-heartbeat, public/assets/parts.js), and is still otherwise, "In use until" the end of the tool session its key holds open, and when it was last seen ($now is the moment seen from); its key,
    by its name as a link to the key's page, with the networks it may be used from (App\Support\Admin\KeyNetworks), where the piece holds
    a working key the person may see; its version, the name and version of the software in it, or Unknown; its screen; and the demonstration it is in,
    with its title where the reference reader knows the name and when it ends, and a sentence that it
    lets nobody in until it ends.

    Add hardware leads, a form that opens in a modal, and each piece that is not retired offers Edit, its one
    form of its name, where it is, what it reads and what it shows, and to start or end a demonstration, each
    a form that opens in a modal, and Delete, an "are you sure" box that carries the piece's version tag as the row read it (App\Support\Admin\RecordTags).
    Each is drawn disabled, with the kit's sentence, where the person may not make the call it makes. A piece that holds no working key, not set up or revoked, offers Set up, an "are you
    sure" box that makes its key; a piece that holds one offers Replace key, another such box, and Revoke
    key, which opens the box that reads the key for its tag. Set up is drawn disabled with its own words
    where the person may not make an API key, and with "Set the building network first" while
    $buildingNetworkEmpty; Replace key and Revoke key with their own words where the person may not replace
    or revoke the key, or may not see it. Set up's
    and Replace key's answers show the key once, so each is a page of its own (data-mh-page) and never
    drawn into a part. A piece whose
    location is out of service says so, with the reason. An area's steward is shown their own area's
    hardware alone. The card is a part of the page marked to be read again every $readAgain seconds
    (public/assets/parts.js); with script off a person reads the page again. Every other press and every
    modal of the page redraws that part in place, and says what was done as a notice. The part reads itself
    again, so a refusal of a press on a piece's row is never drawn in it: it is said as the notice, which
    stays until it is closed, in the server's words with the piece's name in front
    (ListHardware::rowRefusal()), drawn at the top with script off. $more says pieces were left unread. On
    a phone the table's rows stack.

    Releases (HW-15). A piece's Version says, while an order stands, Update pending with the version and
    when it was ordered, and after an order not taken, that the update was not taken, with the last fault
    of the update it reported, until the next order. Its Status shows each fault it reports, a danger badge
    and the fault's text. A text sent by a device is written escaped, on one line and cut short where it is
    long, with the whole line as its title (HardwareWords::faultShown()). A piece whose type takes releases
    and that holds a working key offers Update, a form that opens in a modal, drawn disabled with "Upload a
    release first" where no release of its type is on file. The head of the page is a
    part (ListHardware::HEAD) that the list names, so each read of the list redraws Update all beside Add
    hardware: it opens the same form for every piece, and is drawn disabled with "Update one reader first"
    while $updateAllOffered says no piece states it runs any release on file. The card Releases under the
    list ($releases, a list of HardwareRelease or the refusal of its read) is a part of its own: Add release
    in its head opens the form that uploads one (admin.hardware.uploadRelease) in a modal, and under it the
    table of releases on file, each with Delete behind its "are you sure". An upload and a Delete each
    redraw the card, the list and the head, and a Delete's refusal is drawn in the card. Add release is
    drawn disabled with the kit's sentence, and Delete, Update and Update all with
    ListHardware::MANAGE_NOT_HELD, where the person may not make the call each makes.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\ApiClient\HardwareState')
@use('App\Http\Controllers\Admin\Hardware\DeleteHardwareRelease')
@use('App\Http\Controllers\Admin\Hardware\ListHardware')
@use('App\Http\Controllers\Admin\Hardware\UploadHardwareRelease')
@use('App\Support\Admin\SystemWords')
@use('App\Support\Api\ShownRefusal')
@use('App\Support\Admin\HardwareWords')
@use('App\Support\Admin\KeyNetworks')
@use('App\Support\Admin\ReaderDemonstrations')
<x-layouts.admin title="Hardware">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Hardware" part="hardwareHead">
        Everything attached or placed here: readers, tablets, stations and screens.
        <x-slot:actions>
            <x-permitted-action operation="installHardwareRelease" label="Update all" testid="updateAll" :words="ListHardware::MANAGE_NOT_HELD">
                <x-permitted-action :when="$updateAllOffered" label="Update all" testid="updateAll" :words="ListHardware::UPDATE_ONE_FIRST">
                    <a class="btn btn-outline-primary" href="{{ route('admin.hardware.updateAll') }}" data-mh-modal data-mh-target="hardwareList hardwareHead" data-testid="updateAll">Update all</a>
                </x-permitted-action>
            </x-permitted-action>
            <x-permitted-action operation="addHardware" label="Add hardware" testid="addHardware">
                <a class="btn btn-primary" href="{{ route('admin.hardware.new') }}" data-mh-modal data-mh-target="hardwareList" data-testid="addHardware">Add hardware</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @php($rowRefused = ListHardware::rowRefusal($faults, $hardware))
    @php($releasedTypes = $releases instanceof ShownRefusal ? null : array_map(static fn (\App\ApiClient\HardwareRelease $release): \App\ApiClient\HardwareType|string => $release->type, $releases))
    @if ($rowRefused !== null)
        <x-refusal :refusal="$rowRefused" notice />
    @endif
    <div id="hardwareList" data-mh-part data-mh-read-again="{{ $readAgain }}" data-mh-target="hardwareHead">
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
                                @foreach ($piece->faults as $fault)
                                    <div data-testid="hardwareFault"><span class="badge bg-danger-lt">Fault</span> <span title="{{ HardwareWords::oneLine($fault->text) }}">{{ HardwareWords::faultShown($fault->text) }}</span></div>
                                @endforeach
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
                            <td data-testid="hardwareVersion">{{ HardwareWords::version($piece) }}@if ($piece->release !== null)
                                    <div data-testid="hardwareUpdatePending"><span class="badge bg-info-lt">Update pending</span> To {{ $piece->release->version }}, ordered {{ $moments->show($piece->release->orderedAt) }}</div>
                                @elseif ($piece->releaseNotTaken !== null)
                                    <div data-testid="hardwareUpdateNotTaken"><span class="badge bg-warning-lt">Update to {{ $piece->releaseNotTaken->version }} not taken</span>@if ($piece->releaseNotTaken->fault !== null)
                                        <div class="form-hint" title="{{ HardwareWords::oneLine($piece->releaseNotTaken->fault) }}">{{ HardwareWords::faultShown($piece->releaseNotTaken->fault) }}</div>
                                    @endif</div>
                                @endif</td>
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
                                        <x-permitted-action operation="makeIntegrationKey" label="Set up" testid="setUpHardware" small :words="ListHardware::MAKE_KEYS_NOT_HELD">
                                            <x-permitted-action operation="makeIntegrationKey" :when="! $buildingNetworkEmpty" label="Set up" testid="setUpHardware" small :words="ListHardware::NO_BUILDING_NETWORK">
                                                <x-confirm-action :id="'setUp'.$loop->index" testid="setUpHardware" label="Set up" :title="'Set up '.$piece->name.'?'" confirm="Set up" tone="primary" small page
                                                                  :action="route('admin.hardware.setUp', ['hardwareId' => $piece->id])">
                                                    <p class="mb-0">Its key is shown once, as text and as a QR code. You may be asked to confirm it is you.</p>
                                                </x-confirm-action>
                                            </x-permitted-action>
                                        </x-permitted-action>
                                    @endif
                                    @if ($setUp && $piece->key !== null)
                                        <x-permitted-action operation="replaceIntegrationKey" label="Replace key" testid="replaceHardwareKey" small :words="ListHardware::MANAGE_KEYS_NOT_HELD">
                                            <x-confirm-action :id="'replaceKey'.$loop->index" testid="replaceHardwareKey" label="Replace key" :title="'Set up '.$piece->name.' again?'" confirm="Replace key" tone="primary" small page
                                                              :action="route('admin.hardware.replaceKey', ['hardwareId' => $piece->id, 'integrationKeyId' => $piece->key->id])">
                                                <p class="mb-0">Its key gets a new value, shown once as text and as a QR code. The old value stops working at once. You may be asked to confirm it is you.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                        <x-permitted-action operation="revokeIntegrationKey" label="Revoke key" testid="revokeHardwareKey" small :words="ListHardware::MANAGE_KEYS_NOT_HELD">
                                            <a class="btn btn-sm btn-outline-danger" href="{{ route('admin.hardware.revokeKey', ['hardwareId' => $piece->id, 'integrationKeyId' => $piece->key->id]) }}" data-mh-modal data-mh-target="hardwareList" data-testid="revokeHardwareKey">Revoke key</a>
                                        </x-permitted-action>
                                    @elseif ($setUp)
                                        {{-- The person may not see the piece's key, so its presses name no key and cannot be pressed. --}}
                                        <x-permitted-action operation="replaceIntegrationKey" :when="false" label="Replace key" testid="replaceHardwareKey" small :words="ListHardware::MANAGE_KEYS_NOT_HELD" />
                                        <x-permitted-action operation="revokeIntegrationKey" :when="false" label="Revoke key" testid="revokeHardwareKey" small :words="ListHardware::MANAGE_KEYS_NOT_HELD" />
                                    @endif
                                    @if (HardwareWords::mayBeUpdated($piece))
                                        <x-permitted-action operation="installHardwareRelease" label="Update" testid="updateHardware" small :words="ListHardware::MANAGE_NOT_HELD">
                                            <x-permitted-action :when="$releasedTypes === null || in_array($piece->type, $releasedTypes, true)" label="Update" testid="updateHardware" small :words="ListHardware::UPLOAD_FIRST">
                                                <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.update', ['hardwareId' => $piece->id]) }}" data-mh-modal data-mh-target="hardwareList hardwareHead" data-testid="updateHardware">Update</a>
                                            </x-permitted-action>
                                        </x-permitted-action>
                                    @endif
                                    <x-permitted-action operation="changeHardware" label="Edit" testid="editHardware" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.edit', ['hardwareId' => $piece->id]) }}" data-mh-modal data-mh-target="hardwareList" data-testid="editHardware">Edit</a>
                                    </x-permitted-action>
                                    @php($demonstrationLabel = $piece->demonstration === null ? 'Start a demonstration' : 'Edit the demonstration')
                                    <x-permitted-action operation="startHardwareDemonstration" :label="$demonstrationLabel" testid="startDemonstration" small>
                                        <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.demonstration', ['hardwareId' => $piece->id]) }}" data-mh-modal data-mh-target="hardwareList" data-testid="startDemonstration">{{ $demonstrationLabel }}</a>
                                    </x-permitted-action>
                                    @if ($piece->demonstration !== null)
                                        <x-permitted-action operation="endHardwareDemonstration" label="End the demonstration" testid="endDemonstration" small>
                                            <x-confirm-action :id="'endDemonstration'.$loop->index" testid="endDemonstration" label="End the demonstration" :title="'End the demonstration on '.$piece->name.'?'" confirm="End it" method="delete" tone="primary" small target="hardwareList"
                                                              :action="route('admin.hardware.endDemonstration', ['hardwareId' => $piece->id])" :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Hardware\ListHardware::rowForm($piece->id), $piece->etag)">
                                                <p class="mb-0">It goes back to checking codes and letting people in as usual.</p>
                                            </x-confirm-action>
                                        </x-permitted-action>
                                    @endif
                                    <x-permitted-action operation="retireHardware" label="Delete" testid="retireHardware" small>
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
    @php($deleteRefused = $faults->refusalFor(DeleteHardwareRelease::FORM))
    <x-card title="Releases" id="releasesTitle" part="hardwareReleases" flush testid="releases">
        <x-slot:actions>
            <x-button small :href="route('admin.hardware.releases.new')" modal :target="\App\Http\Controllers\Admin\Hardware\ListHardware::RELEASE_PARTS" operation="uploadHardwareRelease" testid="addRelease">Add release</x-button>
        </x-slot:actions>
        <div class="card-body">
            @if ($deleteRefused !== null)
                <div class="mt-3"><x-refusal :refusal="$deleteRefused" /></div>
            @endif
        </div>
        @if ($releases instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$releases" /></div>
        @elseif ($releases === [])
            <x-empty testid="noReleases">No releases yet. Upload a program to update readers from here.</x-empty>
        @else
            <x-table label="Releases" :headings="['Version', 'Type', 'Size', 'Uploaded', 'Uploaded by']" actions>
                @foreach ($releases as $release)
                    <tr data-testid="releaseRow">
                        <td data-testid="releaseVersionShown">{{ $release->version }}@if ($release->inUse) <span class="badge bg-success-lt" title="A reader runs this version now">Installed</span>@endif</td>
                        <td>{{ HardwareWords::type($release->type) }}</td>
                        <td>{{ SystemWords::size($release->sizeBytes) }}</td>
                        <td>{{ $moments->show($release->createdAt) }}</td>
                        <td>{{ HardwareWords::uploadedBy($release) }}</td>
                        <td>
                            <x-permitted-action operation="removeHardwareRelease" label="Delete" testid="deleteRelease" small :words="ListHardware::MANAGE_NOT_HELD">
                                <x-confirm-action :id="'deleteRelease'.$loop->index" testid="deleteRelease" label="Delete" :title="'Delete release '.$release->version.'?'" confirm="Delete it" method="delete" small target="hardwareReleases hardwareList hardwareHead"
                                                  :action="route('admin.hardware.deleteRelease', ['hardwareReleaseId' => $release->id])">
                                    <p class="mb-0">Its program is deleted, and an update ordered to it ends. A release a reader runs is kept. You may be asked to confirm it is you.</p>
                                </x-confirm-action>
                            </x-permitted-action>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        @endif
    </x-card>
</x-layouts.admin>
