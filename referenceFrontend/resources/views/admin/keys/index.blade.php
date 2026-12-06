{{--
    The integration keys (App\Http\Controllers\Admin\Keys\ListIntegrationKeys), a page at a time, each with
    how it stands and, for a key that signs people in, the client it serves ($clientNames, each client's
    name by its id). Over them stands the list's bar (<x-list-bar>, $bar), drawn from what the list
    declares (App\Http\Controllers\Admin\Keys\IntegrationKeyList): Views, with the saved views of the
    list's report; then one form with Revoked, Stopped checking in, Can see personal data and Maker can no
    longer back it, sent by its one Apply; then Clear all. $filtered says whether a filter is set, and
    $kept and $cursor are the address's filters and page, for the pager. Each key's name leads to its page,
    carrying the list's address ($from), so the page steps through the list as it was filtered. A refusal of a saved view's form is
    shown above the bar. The Key ID is on the key's own
    page only. On a phone the table's rows stack. New key leads to the new key's page, and is drawn
    disabled, with the kit's sentence, where the person lacks the permission to make one.
    A key tied to a piece of hardware says "Key of" the hardware's name in its row, with a link to the
    piece's page.

    Under the keys, the Personal tokens section, the part personalTokensList: every person's personal
    token the caller is shown ($tokens, a page of them, or the refusal of the read), a page at a time by its
    own cursor, each with whose it is (a link to their page), what it may do in the words of $tokenWords,
    and Revoke behind an "are you sure" box that acts in place and draws the section again, its refusal in a
    line under its row, or the page's notice where the row is no longer on the page (every-refusal). For a caller
    without the permission to revoke sign-ins nothing was read ($tokens null), and the section says so.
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
                            <td><x-admin.key-state :key="$key" /></td>
                            <td><x-admin.key-client :key="$key" :name="$key->clientId === null ? null : ($clientNames[$key->clientId] ?? null)" none="No" /></td>
                            <td>{{ $moments->show($key->lastUsedAt) }}</td>
                            <td>{{ $moments->show($key->expiresAt, 'No expiration') }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$keys" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$firstPage"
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
                        <td><x-person-link :id="$personalToken->person->id" :name="$personalToken->person->name" /></td>
                        <x-admin.personal-token-cells :token="$personalToken" :words="$tokenWords" />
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
            <x-admin.pager target="personalTokensList" :list="$tokens" :cursor="$tokens->nextCursor" name="tokensCursor" label="Pages of the personal tokens" footer />
        @endif
    </x-card>
</x-layouts.admin>
