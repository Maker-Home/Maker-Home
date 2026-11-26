{{--
    The Broadcasts page (App\Http\Controllers\Admin\Broadcasts\ListBroadcasts, MSG-4): $broadcasts is a page of the API's
    list, the newest first, $status the status chosen or null for all, as chips that redraw themselves and
    the list in place (ListBroadcasts::LIST), and $cursor the page's cursor. Each row names the broadcast, a link to
    its page, its status, who ordered its send, when it is sent, in the organization's time, and how many it
    went to and reached, summed over its channels (BroadcastWords::total), a dash before its send starts. New
    broadcast opens its form in a modal, whose save goes on to the new broadcast's page, and is drawn disabled where
    the person may not make one (createBroadcast). On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Broadcasts\BroadcastWords')
@use('App\Http\Controllers\Admin\Broadcasts\ListBroadcasts')
@php
    $kept = $status !== null ? ['status' => $status->value] : [];
    $chips = [['label' => 'All', 'href' => route('admin.broadcasts.index'), 'current' => $status === null]];
    foreach (BroadcastWords::STATUSES as $value => $label) {
        $chips[] = ['label' => $label, 'href' => route('admin.broadcasts.index', ['status' => $value]), 'current' => $status?->value === $value];
    }
@endphp
<x-layouts.admin :title="ListBroadcasts::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListBroadcasts::TITLE">
        Messages written once and sent to mailing lists, by email, by text to those who agreed, or to a chat channel.
        <x-slot:actions>
            <x-permitted-action operation="createBroadcast" label="New broadcast" testid="newBroadcast">
                <a class="btn btn-primary" href="{{ route('admin.broadcasts.create') }}" data-mh-modal data-mh-target="broadcastsList" data-testid="newBroadcast">New broadcast</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-chips id="broadcastChips" data-mh-part label="Status" :chips="$chips" :target="\App\Http\Controllers\Admin\Broadcasts\ListBroadcasts::LIST" class="mb-3" data-testid="broadcastChips" />
    <x-card title="Broadcasts" id="broadcastsTitle" part="broadcastsList" flush testid="broadcasts">
        @if ($broadcasts->items === [])
            <x-empty testid="noBroadcasts">{{ $status === null ? 'No broadcast yet.' : 'No broadcast is '.mb_strtolower(BroadcastWords::status($status)).'.' }}</x-empty>
        @else
            <x-table label="Broadcasts" :headings="['Name', 'Status', 'Sent by', 'Send time', 'Recipients', 'Delivered']">
                @foreach ($broadcasts->items as $broadcast)
                    <tr data-testid="broadcastRow">
                        <td><a href="{{ route('admin.broadcasts.show', ['broadcastId' => $broadcast->id]) }}" data-testid="broadcastLink">{{ $broadcast->name }}</a></td>
                        <td><span class="{{ BroadcastWords::badge($broadcast->status) }}" data-testid="broadcastStatus">{{ BroadcastWords::status($broadcast->status) }}</span></td>
                        <td>{{ $broadcast->sendOrderedBy?->name ?? '—' }}</td>
                        <td><x-moment :at="$broadcast->sendAt" /></td>
                        <td data-testid="broadcastRecipients">{{ BroadcastWords::total($broadcast, 'recipients') }}</td>
                        <td data-testid="broadcastDelivered">{{ BroadcastWords::total($broadcast, 'delivered') }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$broadcasts" target="broadcastsList" footer :first="$cursor !== null ? route('admin.broadcasts.index', $kept) : null"
                       :previous="$broadcasts->previousCursor !== null ? route('admin.broadcasts.index', [...$kept, 'cursor' => $broadcasts->previousCursor]) : null"
                       :next="$broadcasts->nextCursor !== null ? route('admin.broadcasts.index', [...$kept, 'cursor' => $broadcasts->nextCursor]) : null" label="Pages of the broadcasts" />
    </x-card>
</x-layouts.admin>
