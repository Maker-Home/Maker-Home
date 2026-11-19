{{--
    The Blasts page (App\Http\Controllers\Admin\Blasts\ListBlasts, MSG-4): $blasts is a page of the API's
    list, the newest first, $status the status chosen or null for all, as chips that redraw themselves and
    the list in place (ListBlasts::LIST), and $cursor the page's cursor. Each row names the blast, a link to
    its page, its status, who ordered its send, when it is sent, in the organization's time, and how many it
    went to and reached, summed over its channels (BlastWords::total), a dash before its send starts. New
    blast opens its form in a modal, whose save goes on to the new blast's page, and is drawn disabled where
    the person may not write blasts ($mayWrite). On a phone the table is a stack of blocks.
--}}
@use('App\Http\Controllers\Admin\Blasts\BlastWords')
@use('App\Http\Controllers\Admin\Blasts\ListBlasts')
@php
    $kept = $status !== null ? ['status' => $status->value] : [];
    $chips = [['label' => 'All', 'href' => route('admin.blasts.index'), 'current' => $status === null]];
    foreach (BlastWords::STATUSES as $value => $label) {
        $chips[] = ['label' => $label, 'href' => route('admin.blasts.index', ['status' => $value]), 'current' => $status?->value === $value];
    }
@endphp
<x-layouts.admin :title="ListBlasts::TITLE">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="ListBlasts::TITLE">
        Messages written once and sent to mailing lists, by email, by text to those who agreed, or to a chat channel.
        <x-slot:actions>
            <x-permitted-action :when="$mayWrite" label="New blast" testid="newBlast">
                <a class="btn btn-primary" href="{{ route('admin.blasts.create') }}" data-mh-modal data-mh-target="blastsList" data-testid="newBlast">New blast</a>
            </x-permitted-action>
        </x-slot:actions>
    </x-page-header>
    @include('admin.shared.done')
    <x-chips id="blastChips" data-mh-part label="Status" :chips="$chips" :target="\App\Http\Controllers\Admin\Blasts\ListBlasts::LIST" class="mb-3" data-testid="blastChips" />
    <x-card title="Blasts" id="blastsTitle" part="blastsList" flush testid="blasts">
        @if ($blasts->items === [])
            <x-empty testid="noBlasts">{{ $status === null ? 'No blast yet.' : 'No blast is '.mb_strtolower(BlastWords::status($status)).'.' }}</x-empty>
        @else
            <x-table label="Blasts" :headings="['Name', 'Status', 'Sent by', 'Send time', 'Recipients', 'Delivered']">
                @foreach ($blasts->items as $blast)
                    <tr data-testid="blastRow">
                        <td><a href="{{ route('admin.blasts.show', ['blastId' => $blast->id]) }}" data-testid="blastLink">{{ $blast->name }}</a></td>
                        <td><span class="{{ BlastWords::badge($blast->status) }}" data-testid="blastStatus">{{ BlastWords::status($blast->status) }}</span></td>
                        <td>{{ $blast->sendOrderedBy?->name ?? '—' }}</td>
                        <td><x-moment :at="$blast->sendAt" /></td>
                        <td data-testid="blastRecipients">{{ BlastWords::total($blast, 'recipients') }}</td>
                        <td data-testid="blastDelivered">{{ BlastWords::total($blast, 'delivered') }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager target="blastsList" footer :first="$cursor !== null ? route('admin.blasts.index', $kept) : null"
                       :next="$blasts->nextCursor !== null ? route('admin.blasts.index', [...$kept, 'cursor' => $blasts->nextCursor]) : null" label="Pages of the blasts" />
    </x-card>
</x-layouts.admin>
