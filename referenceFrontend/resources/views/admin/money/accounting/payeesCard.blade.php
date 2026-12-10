{{--
    Books, a card of the Billing section of a person's page (App\Http\Controllers\Admin\People\ShowPerson,
    QBO-3, QBO-4, W-150), drawn for a person who may read the postings to the books, a part of the page
    (#personPayees) that a pick redraws. It lists the person's customer and vendor there ($payees): the
    plugin's name, Customer or Vendor, the name there and its id there; or the refusal of the read
    ($payeesRefusal). Where an accounting plugin is on and known ($booksPlugin), and only while a posting of
    the person waits for a person to mend it ($payeeWaits, as where a vendor is to be picked), Set vendor and Set customer,
    named by the plugin ("Set QuickBooks vendor"), open the form that picks one from its list in a modal
    (admin.money.accounting.setPayee); each is
    drawn disabled with the kit's words for a person who may not.
--}}
@use('App\ApiClient\AccountingPayeeType')
@php
    $typeWords = static fn (AccountingPayeeType|string $type): string => match ($type) {
        AccountingPayeeType::Customer => 'Customer',
        AccountingPayeeType::Vendor => 'Vendor',
        default => \App\Support\Admin\Words::of($type),
    };
@endphp
<x-card title="Books" id="personPayeesTitle" part="personPayees" flush testid="personPayees">
    @if ($booksPlugin !== null && $payeeWaits)
        <x-slot:actions>
            @foreach (['vendor', 'customer'] as $type)
                <x-button small :href="route('admin.people.accountingPayees.new', ['personId' => $person->id, 'type' => $type])" modal target="personPayees" operation="createAccountingPayee" :testid="'setPayee-'.$type">Set {{ $booksPlugin->name }} {{ $type }}</x-button>
            @endforeach
        </x-slot:actions>
    @endif
    @if ($payeesRefusal !== null)
        <div class="card-body"><x-refusal :refusal="$payeesRefusal" /></div>
    @elseif ($payees === null || $payees === [])
        <x-empty testid="noPayees">Not in the books yet. A customer is made at the first payment posted, and a vendor at the first payment to them.</x-empty>
    @else
        <x-table label="Books" :headings="['Books', 'Type', 'Name', 'ID']">
            @foreach ($payees as $payee)
                <tr data-testid="payeeRow">
                    <td>{{ $payee->plugin }}</td>
                    <td>{{ $typeWords($payee->type) }}</td>
                    <td>{{ $payee->name }}</td>
                    <td data-testid="payeeReference">{{ $payee->reference }}</td>
                </tr>
            @endforeach
        </x-table>
    @endif
</x-card>
