{{--
    The integration keys, a page at a time under the list's bar, each a row that leads to its page, and under
    them the section Personal tokens (API-22, SEC-60). $clientNames is each client's name by its id, for a key
    that signs people in; $bar the list's bar; $filtered whether a filter is set; $kept and $cursor the
    address's filters and page, for the pager; $from the list's address, which each key's link carries, so the
    page steps through the list as it was filtered; $tokens a page of every person's personal token the caller
    is shown, by its own cursor, or the refusal of the read, or null for a caller without the permission to
    revoke sign-ins, when the section says so; $tokenWords the words for what a token may do. A refusal of a
    saved view's form is shown above the bar; the Key ID is on the key's own page only; a key tied to a piece of
    hardware says "Key of" the hardware's name with a link to the piece's page; New key is drawn disabled with
    the kit's sentence where the person may not make one. Revoke on a token stands behind an "are you sure" box
    that acts in place and redraws the section, its refusal in a line under its row, or the page's notice where
    the row has left the page. On a phone the table's rows stack.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@use('App\Support\Api\ShownRefusal')
@php
    $firstPage = $cursor !== null ? route('admin.keys.index', $kept) : null;
@endphp
<x-notices.from every-refusal />
<x-layouts.admin title="API keys">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="API keys">
        An API key lets a script, a door reader or another system use MakerHome without a person signing in.
        <x-slot:actions>
            <x-button variant="primary" :href="route('admin.keys.new')" testid="newKey" operation="makeIntegrationKey">New key</x-button>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Lists\ListViewForms::FORM, 'asNotice' => true])
    <x-list-bar :bar="$bar" label="API keys" class="mb-3" />
    <x-list-bar.results>
        <x-card title="Keys" id="keysTitle" part="keysList" flush testid="integrationKeys">
            @if ($keys->items === [])
                @if ($filtered)
                    <x-empty testid="noKeys">
                        No results.
                        <x-slot:action><x-button :href="route('admin.keys.index')" :target="\App\Support\Admin\Lists\ListBar::TARGET">Show all keys</x-button></x-slot:action>
                    </x-empty>
                @else
                    <x-empty testid="noKeys">
                        No key has been created yet.
                        <x-slot:action>
                            <x-button :href="route('admin.keys.new')" testid="newKeyFromEmpty" operation="makeIntegrationKey">New key</x-button>
                        </x-slot:action>
                    </x-empty>
                @endif
            @else
                <x-table label="API keys" :headings="['Name', 'Status', 'Signs people in', 'Last used', 'Expiration']">
                    @foreach ($keys->items as $key)
                        <tr>
                            <td>
                                <a href="{{ route('admin.keys.show', ['integrationKeyId' => $key->id, ...$from]) }}">{{ $key->name }}</a>
                                @if ($key->hardware !== null)
                                    <div class="form-hint" data-testid="keyForHardware">Key of <a href="{{ route('admin.hardware.show', ['hardwareId' => $key->hardware->id]) }}">{{ $key->hardware->name }}</a></div>
                                @endif
                            </td>
                            <td><x-feature::keys.key-state :key="$key" /></td>
                            <td><x-feature::keys.key-client :key="$key" :name="$key->clientId === null ? null : ($clientNames[$key->clientId] ?? null)" none="No" /></td>
                            <td>{{ $moments->show($key->lastUsedAt) }}</td>
                            <td>{{ $moments->show($key->expiresAt, 'No expiration') }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-pager :list="$keys" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage"
                           :previous="$keys->previousCursor !== null ? route('admin.keys.index', [...$kept, 'cursor' => $keys->previousCursor]) : null"
                           :next="$keys->nextCursor !== null ? route('admin.keys.index', [...$kept, 'cursor' => $keys->nextCursor]) : null" label="Pages of the keys" />
        </x-card>
    </x-list-bar.results>
    <x-card title="Personal tokens" id="personalTokensTitle" part="personalTokensList" flush testid="personalTokens" class="mt-3">
        @if ($tokens === null)
            <div class="card-body">
                <p class="mb-0 text-secondary" data-testid="personalTokensNeedPermission">Needs permission to revoke sign-ins.</p>
            </div>
        @elseif ($tokens instanceof ShownRefusal)
            <div class="card-body"><x-refusal :refusal="$tokens" /></div>
        @elseif ($tokens->items === [])
            <x-empty testid="noAllPersonalTokens">No personal tokens.</x-empty>
        @else
            <x-table label="Personal tokens" :headings="['Owner', 'Name', 'What it may do', 'Created', 'Last used', 'Expires', 'Revoke']" actions>
                @foreach ($tokens->items as $personalToken)
                    <tr>
                        <td><x-person-link :person="$personalToken->person" /></td>
                        <x-feature::keys.personal-token-cells :token="$personalToken" :words="$tokenWords" />
                        <td>
                            <x-confirm-action :id="'revokeToken-'.$personalToken->id" testid="revokeToken" small label="Revoke" confirm="Revoke" :level="3"
                                              :title="'Revoke '.$personalToken->person->name.'\'s token '.$personalToken->name.'?'"
                                              :action="route('admin.keys.revokePersonalToken', ['personId' => $personalToken->person->id, 'personalTokenId' => $personalToken->id])" method="delete"
                                              target="personalTokensList">
                                <p class="mb-0">Scripts that use it stop working at once. {{ $personalToken->person->name }} is told.</p>
                            </x-confirm-action>
                        </td>
                    </tr>
                    @if ($faults->refusalFor(\App\Http\Controllers\Admin\Keys\ListIntegrationKeys::revokeForm($personalToken->id)) !== null)
                        <tr data-testid="revokeTokenRefused">
                            <td colspan="7" data-label="Revoke">@include('admin.shared.formRefusal', ['form' => \App\Http\Controllers\Admin\Keys\ListIntegrationKeys::revokeForm($personalToken->id)])</td>
                        </tr>
                    @endif
                @endforeach
            </x-table>
            <x-pager target="personalTokensList" :list="$tokens" :cursor="$tokens->nextCursor" name="tokensCursor" label="Pages of the personal tokens" footer />
        @endif
    </x-card>
</x-layouts.admin>
