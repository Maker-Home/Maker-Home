{{--
    Each payment company's clearing balance here beside the books' own (docs/design.md QBO-8, W-150): a card
    of the accounting plugin's page and of the page Accounting postings. $balances is listAccountingBalances'
    items, null where it was refused ($balancesRefusal, drawn in the server's words). Each row: the payment
    plugin by its name, what it holds here and has not paid out, and the books' balance of its clearing
    account, "Not read" where the books gave none. $booksName names the books in the heading: the plugin's
    own name on its page, "the books" elsewhere. $cardId is the card's id.
--}}
@use('App\Support\Admin\MoneyWords')
@php($booksName ??= 'the books')
<x-card title="Clearing balances" :id="$cardId" flush testid="clearingBalances" subtitle="What each payment company holds and has not paid out, here and in the books. They agree at month end.">
    @if ($balancesRefusal !== null)
        <div class="card-body"><x-refusal :refusal="$balancesRefusal" /></div>
    @elseif ($balances === null || $balances === [])
        <x-empty testid="noBalances">No payment company's sales are posted to the books.</x-empty>
    @else
        <x-table label="Clearing balances" :headings="['Payment company', 'Here', 'In '.$booksName]">
            @foreach ($balances as $balance)
                <tr data-testid="balanceRow">
                    <td>{{ $balance->paymentPlugin }}</td>
                    <td data-testid="balanceHere">{{ MoneyWords::money($balance->expected) }}</td>
                    <td data-testid="balanceBooks">{{ $balance->books === null ? 'Not read' : MoneyWords::money($balance->books) }}</td>
                </tr>
            @endforeach
        </x-table>
    @endif
</x-card>
