{{--
    The Stuck charges page (App\Http\Controllers\Admin\Money\Payments\ListStuckCharges, PAY-16): $charges
    is a page of the API's list of the charges stuck at their payment company, the newest first, and
    $cursor the page's cursor, $from the list's address, which each row carries, so the page it leads to steps
    through the list. Each row names when it was ordered, which leads to the charge's page where
    it is settled by hand, whose card it is (or that no one is on record yet), its amount and where it
    stands. On a phone the table is a stack of blocks.
--}}
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin title="Stuck charges">
    <x-page-header title="Stuck charges" :back="route('admin.payments.index')" back-label="Payments">
        Charges the payment company has not answered for longer than it should. Look at the payment company's own records, then open one to settle it manually.
    </x-page-header>
    <x-card title="Stuck charges" id="stuckChargesTitle" part="stuckChargesList" flush testid="stuckCharges">
        @if ($charges->items === [])
            <x-empty testid="noStuckCharges">No charge is stuck.</x-empty>
        @else
            <x-table label="Stuck charges" :headings="['Ordered', 'Payer', 'Amount', 'Status']">
                @foreach ($charges->items as $charge)
                    <tr data-testid="stuckChargeRow">
                        <td><a href="{{ route('admin.charges.show', ['chargeId' => $charge->id, ...$from]) }}" data-testid="chargeLink"><x-moment :at="$charge->orderedAt" /></a></td>
                        <td>{{ $charge->payer !== null ? $charge->payer->name : 'No one on record yet' }}</td>
                        <td data-testid="chargeAmount">{{ MoneyWords::money($charge->amount) }}</td>
                        <td><x-status tone="warning">{{ MoneyWords::chargeState($charge->state) }}</x-status></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$charges" target="stuckChargesList" footer :first="$cursor !== null ? route('admin.charges.stuck') : null"
                       :previous="$charges->previousCursor !== null ? route('admin.charges.stuck', ['cursor' => $charges->previousCursor]) : null"
                       :next="$charges->nextCursor !== null ? route('admin.charges.stuck', ['cursor' => $charges->nextCursor]) : null" label="Pages of the stuck charges" />
    </x-card>
</x-layouts.admin>
