{{--
    The report of every holding of a role (App\Http\Controllers\Admin\Roles\ListGivenRoles), with when
    each ends and was last used, so powers nobody uses can be taken back; and, where $shell is given, who
    has a shell on the server: a ShellAccess, or the refusal of a read it is made from. The ticks and
    their Save are drawn disabled where the person may not change the list ($mayChangeShell). Where they
    are given, the keys that read personal data ($readingKeys), the keys that have outlived their maker
    ($outlivingKeys) and the subscriptions that carry personal data ($carryingSubscriptions), each a page
    of the API's list or the refusal of its read; where $certificationHoldings is given, every holding of a
    certification that carries permissions, with until when it counts and its last use, ten at a time.
    $stopped, the roles stopped by training (a page of the API's list, or the refusal of its read), ten at
    a time; under a holding of either list, what its role needs that the holder lacks now and, where one is
    due for renewal, the day it stops (App\Support\Admin\Roles\GivenRoleNeeds); under the role's name in
    both, what the holding is limited to (admin.roles.holdingLimit), named from $limits.
    Save the list redraws its card in place
    (ListGivenRoles::SHELL, public/assets/parts.js), with the dialog that confirms it is you.
    Over the cards stands the list's bar (<x-list-bar>, $bar), drawn from what the list of the holdings declares
    (App\Http\Controllers\Admin\Roles\GivenRolesList): Role and Status, sent by its Apply, then Clear all; they
    narrow the first card, and the cards are the list's results, which the bar redraws in place.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
{{-- Every paged part of the page, which each pager redraws together, so the address describes the screen. --}}
@php($pagedParts = 'holdingsList stoppedList certificationHoldingsList keysReadingPersonalDataList keysOutlivingMakerList subscriptionsCarryingList shellAccess')
<x-notices.from every-refusal />
<x-layouts.admin title="Who has which role">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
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
                                <td><a href="{{ route('admin.roles.person', ['personId' => $holding->person->id]) }}">{{ $holding->person->name }}</a></td>
                                <td>
                                    <a href="{{ route('admin.roles.show', ['roleId' => $holding->role->id]) }}">{{ $holding->role->name }}</a>
                                    @include('admin.roles.holdingLimit', ['holding' => $holding, 'limits' => $limits])
                                    @include('admin.roles.holdingNeeds', ['holding' => $holding])
                                </td>
                                <td>{{ $moments->show($holding->givenAt) }}</td>
                                <td>{{ $moments->show($holding->endsAt, 'No end date') }}</td>
                                <td>{{ $moments->show($holding->lastUsedAt, 'Not used yet') }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
                <x-admin.pager :target="\App\Support\Admin\Lists\ListBar::TARGET" :list="$holdings" :cursor="$holdings->nextCursor" label="Pages of the people and their roles" :footer="true" />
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
                                <td><a href="{{ route('admin.roles.person', ['personId' => $holding->person->id]) }}">{{ $holding->person->name }}</a></td>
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
                    <x-admin.pager :target="$pagedParts" :list="$stopped" :cursor="$stopped->nextCursor" :name="\App\Http\Controllers\Admin\Roles\ListGivenRoles::STOPPED_CURSOR" label="Pages of the roles stopped by training" :footer="true" />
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
                                    <td><a href="{{ route('admin.roles.person', ['personId' => $holding->person->id]) }}">{{ $holding->person->name }}</a></td>
                                    <td><a href="{{ route('admin.certifications.show', ['certificationId' => $holding->certification->id]) }}">{{ $holding->certification->name }}</a></td>
                                    <td>{{ \App\Support\Admin\MembershipWords::day($holding->validUntil, 'Does not expire') }}</td>
                                    <td>{{ $moments->show($holding->lastUsedAt, 'Not used yet') }}</td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @unless ($certificationHoldings instanceof \App\Support\Api\ShownRefusal)
                        <x-admin.pager :target="$pagedParts" :list="$certificationHoldings" :cursor="$certificationHoldings->nextCursor" :name="\App\Http\Controllers\Admin\Roles\ListGivenRoles::CERTIFICATION_HOLDINGS_CURSOR" label="Pages of the certifications that carry permissions" :footer="true" />
                    @endunless
                </x-card>
            @endif
            @if ($readingKeys !== null)
                @include('admin.roles.keysCard', ['keys' => $readingKeys, 'cardId' => 'keysReadingPersonalData', 'title' => 'Keys that can see personal data', 'empty' => 'No key can see personal data.', 'hint' => 'Every key, revoked ones left out, with a permission that lets it see personal data.', 'cursorName' => \App\Http\Controllers\Admin\Roles\ListGivenRoles::READING_KEYS_CURSOR])
            @endif
            @if ($outlivingKeys !== null)
                @include('admin.roles.keysCard', ['keys' => $outlivingKeys, 'cardId' => 'keysOutlivingMaker', 'title' => 'Keys whose maker can no longer back them', 'empty' => 'Every active key still has its maker behind it.', 'hint' => 'Active keys whose maker has left, is suspended or has lost a permission the key was given.', 'cursorName' => \App\Http\Controllers\Admin\Roles\ListGivenRoles::OUTLIVING_KEYS_CURSOR])
            @endif
            @if ($carryingSubscriptions !== null)
                <x-card title="Outgoing webhooks that send personal data" id="subscriptionsCarryingTitle" part="subscriptionsCarryingList" testid="subscriptionsCarryingPersonalData" class="mb-3" flush>
                    @if ($carryingSubscriptions instanceof \App\Support\Api\ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$carryingSubscriptions" /></div>
                    @elseif ($carryingSubscriptions->items === [])
                        <x-empty>No outgoing webhook sends personal data.</x-empty>
                    @else
                        <x-table label="The outgoing webhooks that send personal data" :headings="['URL', 'Things it is told about', 'Last delivery']">
                            @foreach ($carryingSubscriptions->items as $subscription)
                                <tr>
                                    <td><a href="{{ route('admin.webhooks.show', ['webhookSubscriptionId' => $subscription->id]) }}">{{ $subscription->address }}</a></td>
                                    <td>{{ count($subscription->hooks) }}</td>
                                    <td><x-moment :at="$subscription->lastDeliveredAt" /></td>
                                </tr>
                            @endforeach
                        </x-table>
                    @endif
                    @unless ($carryingSubscriptions instanceof \App\Support\Api\ShownRefusal)
                        <x-admin.pager :target="$pagedParts" :list="$carryingSubscriptions" :cursor="$carryingSubscriptions->nextCursor" :name="\App\Http\Controllers\Admin\Roles\ListGivenRoles::CARRYING_SUBSCRIPTIONS_CURSOR" label="Pages of the outgoing webhooks that send personal data" :footer="true" />
                    @endunless
                </x-card>
            @endif
            @if ($shell !== null)
                <x-card title="Who has command-line access to the server" id="shellAccessTitle" part="shellAccess" testid="shellAccess" flush>
                    @if ($shell instanceof \App\Support\Api\ShownRefusal)
                        <div class="card-body"><x-refusal :refusal="$shell" /></div>
                    @else
                        <form method="post" action="{{ route('admin.roles.shellAccess') }}" data-mh-target="{{ \App\Http\Controllers\Admin\Roles\ListGivenRoles::SHELL }}">
                            @csrf
                            <x-record-tag :etag="\App\Support\Admin\RecordTags::forForm(request(), null, $shell->etag)" />
                            @method('PUT')
                            @foreach ($shell->listed() as $personId)
                                <input type="hidden" name="{{ \App\Support\Admin\Roles\ShellAccess::LISTED_FIELD }}[]" value="{{ $personId }}">
                            @endforeach
                            <fieldset class="card-body" {{ $mayChangeShell ? '' : 'disabled' }}>
                                <p class="text-secondary">Tick each system admin who has command-line access to the server. This list is only a record: ticking a name gives nobody access.</p>
                                @forelse ($shell->admins as $admin)
                                    <label class="form-check">
                                        <input class="form-check-input" type="checkbox" name="{{ \App\Support\Admin\Roles\ShellAccess::FIELD }}[]" value="{{ $admin['id'] }}" @checked($admin['listed'])>
                                        <span class="form-check-label">{{ $admin['name'] }}</span>
                                    </label>
                                @empty
                                    <p>Nobody is a system admin.</p>
                                @endforelse
                                @if ($shell->noLonger !== [])
                                    <h3 class="h4 mt-3">Listed, but no longer a system admin</h3>
                                    <p class="text-secondary">Untick each one once their access to the server is removed.</p>
                                    @foreach ($shell->noLonger as $personId)
                                        <label class="form-check" data-testid="shellAccessNoLonger">
                                            <input class="form-check-input" type="checkbox" name="{{ \App\Support\Admin\Roles\ShellAccess::FIELD }}[]" value="{{ $personId }}" checked>
                                            <span class="form-check-label"><a href="{{ route('admin.people.show', ['personId' => $personId]) }}"><code>{{ $personId }}</code></a></span>
                                        </label>
                                    @endforeach
                                @endif
                                @if ($shell->unseen !== [])
                                    <h3 class="h4 mt-3">Listed, but you may not see them</h3>
                                    <p class="text-secondary">You may not see whether these people are still system admins. Ask someone who can before you untick anyone.</p>
                                    @foreach ($shell->unseen as $personId)
                                        <label class="form-check" data-testid="shellAccessUnseen">
                                            <input class="form-check-input" type="checkbox" name="{{ \App\Support\Admin\Roles\ShellAccess::FIELD }}[]" value="{{ $personId }}" checked>
                                            <span class="form-check-label">A person you may not see, id {{ $personId }}</span>
                                        </label>
                                    @endforeach
                                @endif
                            </fieldset>
                            <div class="card-footer">
                                <p class="form-hint">You may be asked to confirm it is you.</p>
                                <x-permitted-action operation="changeSetting" label="Save the list" testid="saveShellAccess">
                                    <button type="submit" class="btn btn-primary" data-testid="saveShellAccess">Save the list</button>
                                </x-permitted-action>
                            </div>
                        </form>
                    @endif
                </x-card>
            @endif
        </x-list-bar.results>
    </x-tab-panel>
</x-layouts.admin>
