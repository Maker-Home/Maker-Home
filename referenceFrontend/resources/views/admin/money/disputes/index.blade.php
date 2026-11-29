{{--
    The Disputes page (App\Http\Controllers\Admin\Money\Disputes\ListDisputes, PAY-11, W-16): $disputes is
    a page of the API's list, the newest first, and $cursor the page's cursor. Over it stands the list's bar
    (<x-list-bar>, $bar), drawn from what the list declares (App\Http\Controllers\Admin\Money\Disputes\DisputeList):
    Views, with the built-in view Open, the Open filter and Clear all; the bar and the list redraw in place
    and the address follows. Each row names the payer, which leads to the
    dispute's page with the list's address ($bar->from), so that page steps through this list; then where it stands, when it was first recorded and the amount its newest report named.
    On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin title="Disputes">
    <x-slot:scripts>
        <script src="/assets/listBar.js?v={{ (int) filemtime(public_path('assets/listBar.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header title="Disputes">
        Payments a payer disputed with their bank. Nothing is done to the member while the bank decides.
    </x-page-header>

    <x-list-bar :bar="$bar" label="Disputes" class="mb-3" />

    <x-list-bar.results>
        <x-card title="Disputes" id="disputesTitle" part="disputesList" flush testid="disputes">
            @if ($disputes->items === [])
                <x-empty testid="noDisputes">{{ $filtered ? 'No dispute is in this list.' : 'No payment has been disputed.' }}</x-empty>
            @else
                <x-table label="Disputes" :headings="['Payer', 'Status', 'Recorded', 'Amount']">
                    @foreach ($disputes->items as $dispute)
                        @php
                            $named = null;
                            foreach (array_reverse($dispute->events) as $event) {
                                if ($event->amount !== null) {
                                    $named = $event->amount;
                                    break;
                                }
                            }
                        @endphp
                        <tr data-testid="disputeRow">
                            <td><a href="{{ route('admin.disputes.show', ['disputeId' => $dispute->id, ...$bar->from]) }}" data-testid="disputeLink">{{ $dispute->payer->name }}</a></td>
                            <td><x-status :tone="MoneyWords::disputeTone($dispute->state)">{{ MoneyWords::disputeState($dispute->state) }}</x-status></td>
                            <td><x-moment :at="$dispute->recordedAt" /></td>
                            <td data-testid="disputeAmount">{{ $named !== null ? MoneyWords::money($named) : 'Not named' }}</td>
                        </tr>
                    @endforeach
                </x-table>
            @endif
            <x-admin.pager :list="$disputes" :target="\App\Support\Admin\Lists\ListBar::TARGET" footer :first="$cursor !== null ? route('admin.disputes.index', $kept) : null"
                           :previous="$disputes->previousCursor !== null ? route('admin.disputes.index', [...$kept, 'cursor' => $disputes->previousCursor]) : null"
                           :next="$disputes->nextCursor !== null ? route('admin.disputes.index', [...$kept, 'cursor' => $disputes->nextCursor]) : null" label="Pages of the disputes" />
        </x-card>
    </x-list-bar.results>
</x-layouts.admin>
