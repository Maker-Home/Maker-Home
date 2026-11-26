{{--
    The Disputes page (App\Http\Controllers\Admin\Money\Disputes\ListDisputes, PAY-11, W-16): $disputes is
    a page of the API's list, the newest first, $all whether every dispute is shown or only the open
    ones, as two chips, which redraw themselves and the list, #disputesList, in place, and $cursor the page's cursor. Each row names the payer, which leads to the
    dispute's page, where it stands, when it was first recorded and the amount its newest report named.
    On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\MoneyWords')
@php
    $kept = $all ? ['show' => 'all'] : [];
    $chips = [
        ['label' => 'Open', 'href' => route('admin.disputes.index'), 'current' => ! $all],
        ['label' => 'All disputes', 'href' => route('admin.disputes.index', ['show' => 'all']), 'current' => $all],
    ];
@endphp
<x-layouts.admin title="Disputes">
    <x-page-header title="Disputes">
        Payments a payer disputed with their bank. Nothing is done to the member while the bank decides.
    </x-page-header>
    @include('admin.shared.done')
    <x-chips id="disputeChips" data-mh-part label="Which disputes" :chips="$chips" target="disputeChips disputesList" class="mb-3" data-testid="disputeChips" />
    <x-card title="Disputes" id="disputesTitle" part="disputesList" flush testid="disputes">
        @if ($disputes->items === [])
            <x-empty testid="noDisputes">{{ $all ? 'No payment has been disputed.' : 'No dispute is open.' }}</x-empty>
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
                        <td><a href="{{ route('admin.disputes.show', ['disputeId' => $dispute->id]) }}" data-testid="disputeLink">{{ $dispute->payer->name }}</a></td>
                        <td><span class="{{ MoneyWords::disputeBadge($dispute->state) }}">{{ MoneyWords::disputeState($dispute->state) }}</span></td>
                        <td><x-moment :at="$dispute->recordedAt" /></td>
                        <td data-testid="disputeAmount">{{ $named !== null ? MoneyWords::money($named) : 'Not named' }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$disputes" target="disputesList" footer :first="$cursor !== null ? route('admin.disputes.index', $kept) : null"
                       :previous="$disputes->previousCursor !== null ? route('admin.disputes.index', [...$kept, 'cursor' => $disputes->previousCursor]) : null"
                       :next="$disputes->nextCursor !== null ? route('admin.disputes.index', [...$kept, 'cursor' => $disputes->nextCursor]) : null" label="Pages of the disputes" />
    </x-card>
</x-layouts.admin>
