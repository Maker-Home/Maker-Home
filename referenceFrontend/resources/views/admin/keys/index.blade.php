{{--
    The integration keys (App\Http\Controllers\Admin\Keys\ListIntegrationKeys), a page at a time, each with
    how it stands and, for a key that signs people in, the client it serves ($clientNames, each client's
    name by its id). The filters are links above the list (<x-chips>), each adding or dropping one word of
    the address, as the API filters: $quiet, $revoked, $readsPersonalData and $outlivesMaker, each null
    where it is not chosen. A filter the address holds that no chip offers is still shown, so it can be
    dropped. The chips and Show all keys redraw the chips, #keyChips, and the list, #keysList, in place.
    The Key ID is on the key's own page only. On a phone the table's rows stack. New key opens the form in a modal, and is drawn
    disabled, with the kit's sentence, where $mayManage says the person lacks the permission to make one.
    It is marked a page (data-mh-page): its save answers with the key's value shown once, on a page of
    its own, never redrawn into this one.
--}}
@inject('moments', 'App\Services\Admin\OrganizationTime')
@php
    $chosen = [];
    foreach (['quiet' => $quiet, 'revoked' => $revoked, 'readsPersonalData' => $readsPersonalData, 'outlivesMaker' => $outlivesMaker] as $filter => $value) {
        if ($value !== null) {
            $chosen[$filter] = $value ? 'yes' : 'no';
        }
    }
    $chip = static function (string $label, string $filter, string $value) use ($chosen): array {
        $current = ($chosen[$filter] ?? null) === $value;
        $next = $chosen;
        if ($current) {
            unset($next[$filter]);
        } else {
            $next[$filter] = $value;
        }

        return ['label' => $label, 'href' => route('admin.keys.index', $next), 'current' => $current];
    };
    $chips = [
        ['label' => 'All keys', 'href' => route('admin.keys.index'), 'current' => $chosen === []],
        $chip('Not revoked', 'revoked', 'no'),
        $chip('Stopped checking in', 'quiet', 'yes'),
        $chip('Can see personal data', 'readsPersonalData', 'yes'),
        $chip('Maker can no longer back it', 'outlivesMaker', 'yes'),
        $chip('Revoked', 'revoked', 'yes'),
    ];
    foreach (['quiet' => 'Checking in', 'readsPersonalData' => 'Cannot see personal data', 'outlivesMaker' => 'Maker still backs it'] as $filter => $label) {
        if (($chosen[$filter] ?? null) === 'no') {
            $chips[] = $chip($label, $filter, 'no');
        }
    }
@endphp
<x-layouts.admin title="API keys">
    <x-page-header title="API keys">
        An API key lets a script, a door reader or another system use MakerHome without a person signing in.
        <x-slot:actions>
            <x-permitted-action :when="$mayManage" label="New key" testid="newKey">
                <a class="btn btn-primary" href="{{ route('admin.keys.new') }}" data-mh-modal data-mh-page data-testid="newKey">New key</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    <x-admin.flash />
    <x-chips id="keyChips" data-mh-part label="Show the keys" :chips="$chips" target="keyChips keysList" class="mb-3" data-testid="keyFilters" />
    <x-card title="Keys" id="keysTitle" part="keysList" flush testid="integrationKeys">
        @if ($keys->items === [])
            @if ($chosen !== [])
                <x-empty testid="noKeys">
                    No results.
                    <x-slot:action><a class="btn btn-outline-secondary" href="{{ route('admin.keys.index') }}" data-mh-target="keyChips keysList">Show all keys</a></x-slot:action>
                </x-empty>
            @else
                <x-empty testid="noKeys">
                    No key has been created yet.
                    <x-slot:action>
                        <x-permitted-action :when="$mayManage" label="New key" testid="newKeyFromEmpty">
                            <a class="btn btn-outline-primary" href="{{ route('admin.keys.new') }}" data-mh-modal data-mh-page data-testid="newKeyFromEmpty">New key</a>
                        </x-permitted-action>
                    </x-slot:action>
                </x-empty>
            @endif
        @else
            <x-table label="API keys" :headings="['Name', 'Status', 'Signs people in', 'Last used', 'Expiration']">
                @foreach ($keys->items as $key)
                    <tr>
                        <td><a href="{{ route('admin.keys.show', ['integrationKeyId' => $key->id]) }}">{{ $key->name }}</a></td>
                        <td><x-admin.key-state :key="$key" /></td>
                        <td><x-admin.key-client :key="$key" :name="$key->clientId === null ? null : ($clientNames[$key->clientId] ?? null)" none="No" /></td>
                        <td>{{ $moments->show($key->lastUsedAt) }}</td>
                        <td>{{ $moments->show($key->expiresAt, 'No expiration') }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="keysList" :cursor="$keys->nextCursor" label="Pages of the keys" footer />
    </x-card>
</x-layouts.admin>
