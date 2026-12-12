{{--
    The Hardware page (App\Http\Controllers\Admin\Hardware\ListHardware): over the list stands its bar
    (<x-list-bar>, $bar), with Deleted alone and its built-in view, the retired pieces left out unless it asks
    for them alone, and $kept the address's filter. Everything the organization has
    attached or placed, by name, each with its type, the types of credential it reads and its location in words; its status, the state the
    server worked out as the page was loaded, with a dot beside it, "In use until" the end of the tool session its key holds open, and when it was last seen ($now is the moment seen from); its key,
    by its name as a link to the key's page, with the networks it may be used from (App\Support\Admin\KeyNetworks), where the piece holds
    a working key the person may see; its version, the name and version of the software in it, or Unknown; and its screen, a web page by its address shortened to fit with the whole as its title.

    Each piece's name leads to its page (admin.hardware.show), which is its form and holds its acts in More,
    carrying the list's address ($from), so that page steps through this list; a row holds no act. Add
    hardware leads, a form that opens in a modal, whose save redraws the list in place with the new piece. A
    piece whose location is out of service says so, with the reason. An area's steward is shown their own
    area's hardware alone. The card is a part of the page, which a press redraws in place; the list shows
    each piece as it was when the page was loaded, and the browser's reload shows it as it now is. $more
    says pieces were left unread. On a phone the table's rows stack.

    Releases (HW-15). A piece's Version says, while an order stands, Update pending with the version and
    when it was ordered, and after an order not taken, that the update was not taken, with the last fault
    of the update it reported, until the next order. Its Status shows each fault it reports, a danger badge
    and the fault's text. A text sent by a device is written escaped, on one line and cut short where it is
    long, with the whole line as its title (HardwareWords::faultShown()). Install update on one piece is in
    its page's More. The head of the page is a
    part (ListHardware::HEAD), which a press that changes the releases redraws, Install all updates beside
    Add hardware: it opens the same form for every piece, and is drawn disabled with "Update one reader first"
    while $updateAllOffered says no piece states it runs any release on file. The card Releases under the
    list ($releases, a list of HardwareRelease or the refusal of its read) is a part of its own: Add release
    in its head opens the form that uploads one (admin.hardware.uploadRelease) in a modal, and under it the
    table of releases on file, each with Delete behind its "are you sure". An upload and a Delete each
    redraw the card, the list and the head, and a Delete's refusal is drawn in the card. Add release is
    drawn disabled with the kit's sentence, and Delete and Install all updates with
    ListHardware::MANAGE_NOT_GRANTED, where the person may not make the call each makes.

    Plain HTTP for legacy hardware (SEC-68). $plainHttpOn is the setting as read, null where the person may not
    read settings: while it is true a red banner of words alone stands above the list, outside every part a
    press redraws, and the head offers Plain HTTP setting, which leads to the setting's page, drawn disabled
    with the kit's sentence for a person who may not change settings. Each legacy piece's Status carries a red Plain HTTP for everyone who sees it, and where the
    setting was read and is off, HardwareWords::PLAIN_HTTP_OFF.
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
<x-layouts.admin title="Hardware">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Hardware" part="hardwareHead">
        Everything attached or placed here: readers, tablets, stations and screens.
        <x-slot:actions>
            <x-permitted-action operation="installHardwareRelease" label="Install all updates" testid="updateAll" :words="ListHardware::MANAGE_NOT_GRANTED">
                <x-permitted-action :when="$updateAllOffered" label="Install all updates" testid="updateAll" :words="ListHardware::UPDATE_ONE_FIRST">
                    <x-button :href="route('admin.hardware.updateAll')" modal target="hardwareList hardwareHead" testid="updateAll">Install all updates</x-button>
                </x-permitted-action>
            </x-permitted-action>
            @if ($plainHttpOn === true)
                <x-button :href="route('admin.settings.show', ['settingKey' => HardwareWords::PLAIN_HTTP_SETTING])" operation="setSetting" testid="plainHttpSetting">Plain HTTP setting</x-button>
            @endif
            <x-button variant="primary" :href="route('admin.hardware.new')" modal target="hardwareList" testid="addHardware" operation="addHardware">Add hardware</x-button>
        </x-slot:actions>
    </x-page-header>
    @if ($plainHttpOn === true)
        <x-alert tone="danger" icon="alert-triangle" title="Plain HTTP is on for legacy hardware" data-testid="plainHttpBanner">
            Legacy hardware calls the server over plain HTTP. This is not secure: anyone on the building network can read its key and the card numbers it sends, and can answer in the server's place. It is kept only until the legacy hardware is removed, and it turns itself off when none is left.
        </x-alert>
    @endif
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="Hardware" class="mb-3" />
    <x-list-bar.results>
        <div id="hardwareList" data-mh-part>
            <x-card title="Hardware" id="hardwareTitle" flush testid="hardware">
                @if ($hardware === [] && \App\Support\Admin\Lists\ListFilter::retiredAlone($kept))
                    <x-empty testid="noRetired">No deleted hardware.</x-empty>
                @elseif ($hardware === [])
                    <x-empty testid="noHardware">
                        Nothing is attached or placed yet. Add a reader, then set it up to give it its key.
                    </x-empty>
                @else
                    <x-table label="Hardware" :headings="['Name', 'Type', 'Reads', 'Location', 'Status', 'Key', 'Version', 'Screen']">
                        @foreach ($hardware as $piece)
                            @php($setUp = HardwareWords::hasWorkingKey($piece))
                            @php($lastSeen = HardwareWords::lastSeen($piece, $now))
                            <tr data-testid="hardwareRow">
                                <td><a href="{{ route('admin.hardware.show', ['hardwareId' => $piece->id, ...$from]) }}" data-testid="hardwareName">{{ $piece->name }}</a></td>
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
                                    @if ($piece->unlockedUntil !== null)
                                        <div><x-status tone="warning" data-testid="hardwareUnlocked">{{ \App\Support\Admin\HardwareWords::unlocked($piece, $moments->zone()) }}</x-status></div>
                                    @endif
                                    @if (! $piece->inService)
                                        <div data-testid="hardwareOutOfService"><x-status tone="danger">Out of service</x-status> {{ $piece->outOfServiceReason }}</div>
                                    @endif
                                    @if ($lastSeen !== null)
                                        <div class="form-hint" data-testid="hardwareLastSeen">{{ $lastSeen }}</div>
                                    @endif
                                    @foreach ($piece->faults as $fault)
                                        <div data-testid="hardwareFault"><x-status tone="danger">Fault</x-status> <span title="{{ HardwareWords::oneLine($fault->text) }}">{{ HardwareWords::faultShown($fault->text) }}</span></div>
                                    @endforeach
                                    @if (HardwareWords::plainHttp($piece))
                                        <div data-testid="hardwarePlainHttp"><x-status tone="danger">Plain HTTP</x-status>@if ($plainHttpOn === false) {{ HardwareWords::PLAIN_HTTP_OFF }}@endif</div>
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
                                <td data-testid="hardwareVersion">{{ HardwareWords::version($piece) }}@if ($piece->release !== null)
                                        <div data-testid="hardwareUpdatePending"><x-status tone="info">Update pending</x-status> To {{ $piece->release->version }}, ordered {{ $moments->show($piece->release->orderedAt) }}</div>
                                    @elseif ($piece->releaseNotTaken !== null)
                                        <div data-testid="hardwareUpdateNotTaken"><x-status tone="warning">Update to {{ $piece->releaseNotTaken->version }} not taken</x-status>@if ($piece->releaseNotTaken->fault !== null)
                                            <div class="form-hint" title="{{ HardwareWords::oneLine($piece->releaseNotTaken->fault) }}">{{ HardwareWords::faultShown($piece->releaseNotTaken->fault) }}</div>
                                        @endif</div>
                                    @endif</td>
                                <td data-testid="hardwareScreen" @if ($piece->screen->url !== null) title="{{ $piece->screen->url }}" @endif>{{ HardwareWords::screen($piece) }}</td>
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
    </x-list-bar.results>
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
                        <td data-testid="releaseVersionShown">{{ $release->version }}@if ($release->inUse) <x-status tone="success" title="A reader runs this version now">Installed</x-status>@endif</td>
                        <td>{{ HardwareWords::type($release->type) }}</td>
                        <td>{{ SystemWords::size($release->sizeBytes) }}</td>
                        <td>{{ $moments->show($release->createdAt) }}</td>
                        <td>{{ HardwareWords::uploadedBy($release) }}</td>
                        <td>
                            <x-permitted-action operation="removeHardwareRelease" label="Delete" testid="deleteRelease" small :words="ListHardware::MANAGE_NOT_GRANTED">
                                <x-confirm-action :id="'deleteRelease'.$loop->index" testid="deleteRelease" label="Delete" :title="'Delete release '.$release->version.'?'" confirm="Delete" method="delete" small target="hardwareReleases hardwareList hardwareHead"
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
