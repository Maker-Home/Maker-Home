{{--
    The Stuck refunds page (App\Http\Controllers\Admin\Money\Payments\ListStuckRefunds, PAY-10, PAY-16):
    $orders is a page of the API's list of the refunds stuck at their payment company, the newest first,
    and $cursor the page's cursor, $from the list's address, which each row carries, so the page it leads to steps
    through the list. Each row names when it was ordered, which leads to the refund's page with the list's address
    where it is settled by hand, whom the money goes back to, its amount and where it stands. On a phone
    the table is a stack of blocks.
--}}
@use('App\Support\Admin\MoneyWords')
<x-layouts.admin title="Stuck refunds">
    <x-page-header title="Stuck refunds" :back="route('admin.payments.index')" back-label="Payments">
        Refunds the payment company has not answered for longer than it should. Look at the payment company's own records, then open one to settle it manually.
    </x-page-header>
    <x-card title="Stuck refunds" id="stuckRefundsTitle" part="stuckRefundsList" flush testid="stuckRefunds">
        @if ($orders->items === [])
            <x-empty testid="noStuckRefunds">No refund is stuck.</x-empty>
        @else
            <x-table label="Stuck refunds" :headings="['Ordered', 'Payer', 'Amount', 'Status']">
                @foreach ($orders->items as $order)
                    <tr data-testid="stuckRefundRow">
                        <td><a href="{{ route('admin.refundOrders.show', ['refundOrderId' => $order->id, ...$from]) }}" data-testid="refundOrderLink"><x-moment :at="$order->orderedAt" /></a></td>
                        <td><x-person-link :person="$order->payer" /></td>
                        <td data-testid="refundOrderAmount">{{ MoneyWords::money($order->amount) }}</td>
                        <td><x-status tone="warning">{{ MoneyWords::refundState($order->state) }}</x-status></td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        <x-admin.pager :list="$orders" target="stuckRefundsList" footer :first="$cursor !== null ? route('admin.refundOrders.stuck') : null"
                       :previous="$orders->previousCursor !== null ? route('admin.refundOrders.stuck', ['cursor' => $orders->previousCursor]) : null"
                       :next="$orders->nextCursor !== null ? route('admin.refundOrders.stuck', ['cursor' => $orders->nextCursor]) : null" label="Pages of the stuck refunds" />
    </x-card>
</x-layouts.admin>
