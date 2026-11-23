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
    list ($releases, a list of HardwareRelease or the refusal of its read) is a part of its own that no read
    redraws, so a file chosen in its form stays: the form to upload one in a row, Type offering only the
    types that take releases, and the table of releases on file, each with Delete behind its "are you
    sure". Each press in the card redraws the card, the list and the head, and its refusal is drawn in the
    card. Upload, Delete, Update and Update all are drawn disabled with ListHardware::MANAGE_NOT_HELD
    without $mayManage.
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
            <x-permitted-action :when="$mayManage" label="Update all" testid="updateAll" :words="ListHardware::MANAGE_NOT_HELD">
                <x-permitted-action :when="$updateAllOffered" label="Update all" testid="updateAll" :words="ListHardware::UPDATE_ONE_FIRST">
                    <a class="btn btn-outline-primary" href="{{ route('admin.hardware.updateAll') }}" data-mh-modal data-mh-target="hardwareList hardwareHead" data-testid="updateAll">Update all</a>
                </x-permitted-action>
            </x-permitted-action>
            <x-permitted-action :when="$mayManage" label="Add hardware" testid="addHardware">
                <a class="btn btn-primary" href="{{ route('admin.hardware.new') }}" data-mh-modal data-mh-target="hardwareList" data-testid="addHardware">Add hardware</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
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
                                    @if (HardwareWords::mayBeUpdated($piece))
                                        <x-permitted-action :when="$mayManage" label="Update" testid="updateHardware" small :words="ListHardware::MANAGE_NOT_HELD">
                                            <x-permitted-action :when="$releasedTypes === null || in_array($piece->type, $releasedTypes, true)" label="Update" testid="updateHardware" small :words="ListHardware::UPLOAD_FIRST">
                                                <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.hardware.update', ['hardwareId' => $piece->id]) }}" data-mh-modal data-mh-target="hardwareList hardwareHead" data-testid="updateHardware">Update</a>
                                            </x-permitted-action>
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
    @php($uploadRefused = $faults->refusalFor(UploadHardwareRelease::FORM))
    @php($deleteRefused = $faults->refusalFor(DeleteHardwareRelease::FORM))
    @php($chosenType = $uploadRefused !== null ? (string) old(UploadHardwareRelease::TYPE_FIELD, '') : '')
    <x-card title="Releases" id="releasesTitle" part="hardwareReleases" flush testid="releases">
        <div class="card-body">
            <form method="post" action="{{ route('admin.hardware.upload') }}" enctype="multipart/form-data" data-mh-file-not-arrived="{{ app(\App\Support\Kit\FileUploads::class)->notArrived() }}" data-mh-target="hardwareReleases hardwareList hardwareHead" data-testid="uploadRelease">
                @csrf
                @if ($uploadRefused !== null)
                    <x-refusal :refusal="$uploadRefused" />
                @endif
                <fieldset {{ $mayManage ? '' : 'disabled' }}>
                    <div class="row g-2 align-items-end">
                        <div class="col-sm-auto">
                            <label class="form-label" for="releaseType">Type</label>
                            <select @class(['form-select', 'is-invalid' => $uploadRefused?->concerns(UploadHardwareRelease::TYPE_FIELD)]) id="releaseType" name="{{ UploadHardwareRelease::TYPE_FIELD }}" data-testid="releaseType">
                                @foreach (HardwareWords::releaseTypes() as $type)
                                    <option value="{{ $type->value }}" @selected($chosenType === $type->value)>{{ HardwareWords::type($type) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm">
                            <label class="form-label" for="releaseFile">File</label>
                            <input type="file" @class(['form-control', 'is-invalid' => $uploadRefused?->concerns(UploadHardwareRelease::FILE_FIELD)]) id="releaseFile" name="{{ UploadHardwareRelease::FILE_FIELD }}" required aria-describedby="releaseHint" data-testid="releaseFile">
                        </div>
                        <div class="col-sm-auto">
                            <label class="form-label" for="releaseVersion">Version</label>
                            <input type="text" @class(['form-control', 'is-invalid' => $uploadRefused?->concerns(UploadHardwareRelease::VERSION_FIELD)]) id="releaseVersion" name="{{ UploadHardwareRelease::VERSION_FIELD }}" value="{{ $uploadRefused !== null ? old(UploadHardwareRelease::VERSION_FIELD, '') : '' }}" placeholder="0.4.0" maxlength="32" required autocomplete="off" data-testid="releaseVersion">
                        </div>
                        <div class="col-sm-auto">
                            <x-permitted-action :when="$mayManage" label="Upload" testid="uploadReleaseSubmit" :words="ListHardware::MANAGE_NOT_HELD">
                                <button type="submit" class="btn btn-primary" data-testid="uploadReleaseSubmit">Upload</button>
                            </x-permitted-action>
                        </div>
                    </div>
                    <div class="form-hint" id="releaseHint">A corrected program takes a new version. You may be asked to confirm it is you.</div>
                </fieldset>
            </form>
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
                            <x-permitted-action :when="$mayManage" label="Delete" testid="deleteRelease" small :words="ListHardware::MANAGE_NOT_HELD">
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
