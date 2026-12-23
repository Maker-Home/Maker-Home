{{--
    The Hardware page for an admin: everything the organization has attached or placed, by name, under its
    list's bar, with the card Releases and the head's Update all (HW-1, HW-2, HW-15, SEC-68, ADM-16). $bar
    is the bar, $kept the address's filter, $now the moment seen from, $more whether pieces were left
    unread, $releases the releases on file or the refusal of their read, $updateAllOffered whether any piece
    states it runs a release on file, and $plainHttpOn the setting of plain HTTP for legacy hardware as
    read, null where the person may not read settings. Each piece's name leads to its page, carrying the
    list's address ($from), and a row holds no act. A text a device sent is written escaped, on one line and
    cut short, with the whole as its title.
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
            <x-button variant="primary" :href="route('admin.hardware.new')" testid="addHardware" operation="addHardware">New hardware</x-button>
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
