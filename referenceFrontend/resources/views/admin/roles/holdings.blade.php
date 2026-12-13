{{--
    The report of every holding of a role (App\Http\Controllers\Admin\Roles\ListRoleGrants), with when
    each ends and was last used, so powers nobody uses can be taken back; and, where $shell is given, who
    has a shell on the server: a ShellAccess, or the refusal of a read it is made from, as a line of pills
    (<x-pills-field>), each person added through a search of the system admins by name (admin.picks.globalAdmins); a person
    listed who holds the role no more, or whom the person may not see, is a pill marked so, removed as any
    other. The line and its Save are drawn disabled where the person may not change the list ($mayChangeShell). Where they
    are given, the keys that have outlived their maker ($outlivingKeys), a page of the API's list or the
    refusal of its read; where $certificationHoldings is given, every holding of a
    certification that carries permissions, with until when it counts and its last use, ten at a time.
    $stopped, the roles stopped by training (a page of the API's list, or the refusal of its read), ten at
    a time; under a holding of either list, what its role needs that the holder lacks now and, where one is
    due for renewal, the day it stops (App\Support\Admin\Roles\RoleGrantNeeds); under the role's name in
    both, what the holding is limited to (admin.roles.holdingLimit), named from $limits.
    Save redraws its card in place
    (ListRoleGrants::SHELL, public/assets/parts.js), with the dialog that confirms it is you.
    Over the cards stands the list's bar (<x-list-bar>, $bar), drawn from what the list of the holdings declares
    (App\Http\Controllers\Admin\Roles\RoleGrantsList): Role and Status, sent by its Apply, then Clear all; they
    narrow the first card, and the cards are the list's results, which the bar redraws in place.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
{{-- Every paged part of the page, which each pager redraws together, so the address describes the screen. --}}
@php($pagedParts = 'holdingsList stoppedList certificationHoldingsList keysOutlivingMakerList shellAccess')
<x-layouts.admin title="Who has which role">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header part="tabHead" title="Who has which role">
        When each role ends and when it was last used, so a role nobody uses can be taken back.
    </x-page-header>
    @include('admin.roles.tabs')

    <x-tab-panel>
        <x-list-bar :bar="$bar" label="Who has which role" class="mb-3" />
        <x-list-bar.results>
            <x-card title="Everyone with a role" id="holdingsTitle" part="holdingsList" testid="holdings" class="mb-3" flush>
                @if ($holdings->items === [])
                    <x-empty icon="user">{{ $filtered ? 'Nobody in this list.' : 'Nobody has a role.' }}</x-empty>
                @else
                    <x-table label="The people and their roles" :headings="['Person', 'Role', 'Given', 'Ends', 'Last used']">
                        @foreach ($holdings->items as $holding)
                            <tr>
                                <td><x-person-link :person="$holding->person" :href="route('admin.roles.person', ['personId' => $holding->person->id])" /></td>
                                <td>
                                    <a href="{{ route('admin.roles.show', ['roleId' => $holding->role->id]) }}">{{ $holding->role->name }}</a>
                                    @include('admin.roles.holdingLimit', ['holding' => $holding, 'limits' => $limits])
                                    @include('admin.roles.holdingNeeds', ['holding' => $holding])
                                </td>
                                <td>{{ $moments->show($holding->grantedAt) }}</td>
                                <td>{{ $moments->show($holding->endsAt, 'No end date') }}</td>
                                <td>{{ $moments->show($holding->lastUsedAt, 'Not used yet') }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$holdings" :cursor="$holdings->nextCursor" label="Pages of the people and their roles" :footer="true" />
            </x-card>
            <x-card title="Roles stopped by training" id="stoppedTitle" part="stoppedList" testid="rolesStopped" class="mb-3" flush>
                @if ($stopped instanceof \App\Support\Api\ShownRefusal)
                    <div class="card-body"><x-refusal :refusal="$stopped" /></div>
                @elseif ($stopped->items === [])
                    <x-empty>No role is stopped by training.</x-empty>
                @else
                    <x-table label="The people whose role is stopped by training" :headings="['Person', 'Role', 'Training']">
                        @foreach ($stopped->items as $holding)
                            <tr data-testid="roleStopped">
                                <td><x-person-link :person="$holding->person" :href="route('admin.roles.person', ['personId' => $holding->person->id])" /></td>
                                <td>
                                    <a href="{{ route('admin.roles.show', ['roleId' => $holding->role->id]) }}">{{ $holding->role->name }}</a>
                                    @include('admin.roles.holdingLimit', ['holding' => $holding, 'limits' => $limits])
                                </td>
                                <td>@include('admin.roles.holdingNeeds', ['holding' => $holding])</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                @unless ($stopped instanceof \App\Support\Api\ShownRefusal)
                    <x-pager :target="$pagedParts" :list="$stopped" :cursor="$stopped->nextCursor" :name="\App\Http\Controllers\Admin\Roles\ListRoleGrants::STOPPED_CURSOR" label="Pages of the roles stopped by training" :footer="true" />
                @endunless
            </x-card>
            @if ($certificationHoldings !== null)
                <x-card title="Certifications that carry permissions" id="certificationHoldingsTitle" part="certificationHoldingsList" testid="certificationHoldingsCarrying" class="mb-3" flush>
                    @if ($certificationHoldings instanceof \App\Support\Api\ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$certificationHoldings" /></div>
                    @elseif ($certificationHoldings->items === [])
                        <x-empty>Nobody holds a certification that carries permissions.</x-empty>
                    @else
                        <x-table label="The people and the certifications that carry permissions" :headings="['Person', 'Certification', 'Counts until', 'Last used']">
                            @foreach ($certificationHoldings->items as $holding)
                                <tr data-testid="certificationHoldingCarrying">
                                    <td><x-person-link :person="$holding->person" :href="route('admin.roles.person', ['personId' => $holding->person->id])" /></td>
                                    <td><a href="{{ route('admin.certifications.show', ['certificationId' => $holding->certification->id]) }}">{{ $holding->certification->name }}</a></td>
                                    <td>{{ \App\Support\Admin\MembershipWords::day($holding->validUntil, 'Does not expire') }}</td>
                                    <td>{{ $moments->show($holding->lastUsedAt, 'Not used yet') }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @unless ($certificationHoldings instanceof \App\Support\Api\ShownRefusal)
                        <x-pager :target="$pagedParts" :list="$certificationHoldings" :cursor="$certificationHoldings->nextCursor" :name="\App\Http\Controllers\Admin\Roles\ListRoleGrants::CERTIFICATION_HOLDINGS_CURSOR" label="Pages of the certifications that carry permissions" :footer="true" />
                    @endunless
                </x-card>
            @endif
            @if ($outlivingKeys !== null)
                @include('admin.roles.keysCard', ['keys' => $outlivingKeys, 'cardId' => 'keysOutlivingMaker', 'title' => 'Keys whose maker can no longer back them', 'empty' => 'Every active key still has its maker behind it.', 'hint' => 'Active keys whose maker has left, is suspended or has lost a permission the key was given.', 'cursorName' => \App\Http\Controllers\Admin\Roles\ListRoleGrants::OUTLIVING_KEYS_CURSOR])
            @endif
            @if ($shell !== null)
                <x-card title="Who has command-line access to the server" id="shellAccessTitle" part="shellAccess" testid="shellAccess" flush>
                    @if ($shell instanceof \App\Support\Api\ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$shell" /></div>
                    @else
                        <form method="post" action="{{ route('admin.roles.shellAccess') }}" data-mh-target="{{ \App\Http\Controllers\Admin\Roles\ListRoleGrants::SHELL }}">
                            @csrf
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), \App\Http\Controllers\Admin\Roles\ListRoleGrants::SHELL_FORM, $shell->etag)" />
                            @method('PUT')
                            @foreach ($shell->listed() as $personId)
                                <input type="hidden" name="{{ \App\Support\Admin\Roles\ShellAccess::LISTED_FIELD }}[]" value="{{ $personId }}">
                            @endforeach
                            <fieldset class="card-body" {{ $mayChangeShell ? '' : 'disabled' }}>
                                @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Roles\ListRoleGrants::SHELL_FORM])
                                <p class="text-secondary">Add each system admin who has command-line access to the server. This list is only a record: adding a name gives nobody access.</p>
                                <x-pills-field :form="\App\Http\Controllers\Admin\Roles\ListRoleGrants::SHELL_FORM" :field="\App\Support\Admin\Roles\ShellAccess::FIELD" :name="\App\Support\Admin\Roles\ShellAccess::FIELD" label="People" :chosen="$shell->chosen()"
                                               :search="route('admin.picks.globalAdmins')" add-label="+ Add a system admin" :no-permission="! $mayChangeShell" testid="shellAccessPeople" />
                                @if ($shell->noLonger !== [])
                                    <p class="text-secondary mb-0" data-testid="shellAccessNoLonger">A person marked No longer a system admin is listed but holds the role no more: remove each once their access to the server is removed.</p>
                                @endif
                                @if ($shell->unseen !== [])
                                    <p class="text-secondary mb-0" data-testid="shellAccessUnseen">You may not see whether a person marked Not shown to you is still a system admin. Ask someone who can before you remove anyone.</p>
                                @endif
                            </fieldset>
                            <div class="card-footer">
                                <p class="form-hint">You may be asked to confirm it is you.</p>
                                <x-button variant="primary" testid="saveShellAccess" operation="changeSetting">Save</x-button>
                            </div>
                        </form>
                    @endif
                </x-card>
            @endif
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
