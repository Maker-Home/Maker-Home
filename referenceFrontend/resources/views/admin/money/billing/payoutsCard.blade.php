{{--
    The Credit paid out card of the Billing section of one person's page (App\Http\Controllers\Admin\People\ShowPerson,
    App\Http\Controllers\Admin\Money\Billing\PayerBillingReader, PAY-41): every order to pay their credit out,
    made, confirmed, waiting or lapsed, the newest first, a page at a time ($payoutOrders,
    listPersonCreditPayoutOrders, $payoutsCursor its cursor), each row when it was ordered, a link to the
    order's page, its amount, how it is paid and its status. Each link carries this page's address as the
    list's (App\Http\Controllers\Admin\Money\Accounts\PayoutOrderList), with this card's page, so the order's
    page steps through the person's orders and leads back to this tab. In the card's place stands the kit's
    sentence where the caller may not list them, the sentence that they can't see them where the list was
    refused at the records, or else the server's refusal. It is
    the part payoutsList, which its pager redraws with the page's other paged cards (ShowPerson::PAGED),
    keeping their places (ShowPerson::KEPT).
--}}
@use('App\Http\Controllers\Admin\Money\Accounts\PayoutOrderList')
@use('App\Http\Controllers\Admin\Money\Billing\PayerBillingReader')
@use('App\Http\Controllers\Admin\People\ShowPerson')
@use('App\Support\Admin\Lists\ListUrl')
@use('App\Support\Admin\MoneyWords')
@use('App\Support\Api\ShownRefusal')
@php
    $payoutFrom = [ListUrl::FIELD => route(PayoutOrderList::ROUTE, array_filter([PayoutOrderList::PARAMETER => $person->id, PayerBillingReader::PAYOUTS_CURSOR => $payoutsCursor], is_string(...)), false)];
@endphp
<x-card title="Credit paid out" id="payoutsTitle" part="payoutsList" flush testid="payoutOrders">
    @if ($payoutOrders === null)
        <x-empty testid="payoutsHidden">{{ \App\Support\Kit\NoPermission::WORDS }}</x-empty>
    @elseif (is_string($payoutOrders))
        <x-empty testid="payoutsHidden">{{ $payoutOrders }}</x-empty>
    @elseif ($payoutOrders instanceof ShownRefusal)
        <div class="card-body"><x-refusal :refusal="$payoutOrders" /></div>
    @elseif ($payoutOrders->items === [])
        <x-empty testid="noPayouts">None of their credit has been paid out.</x-empty>
    @else
        <x-table label="Credit paid out" :headings="['Ordered', 'Amount', 'Method', 'Status']">
            @foreach ($payoutOrders->items as $order)
                <tr data-testid="payoutRow">
                    <td><a href="{{ route('admin.creditPayouts.show', ['creditPayoutOrderId' => $order->id, ...$payoutFrom]) }}" data-testid="payoutLink"><x-moment :at="$order->orderedAt" /></a></td>
                    <td>{{ MoneyWords::money($order->amount) }}</td>
                    <td>{{ MoneyWords::externalMethod($order->method) }}</td>
                    <td>{{ MoneyWords::payoutState($order->state) }}</td>
                </tr>
            @endforeach
        </x-table>
        <x-pager :target="ShowPerson::PAGED" footer :list="$payoutOrders" :cursor="$payoutOrders->nextCursor" :name="PayerBillingReader::PAYOUTS_CURSOR"
                 :filters="ShowPerson::KEPT" label="Pages of the credit paid out" />
    @endif
</x-card>
