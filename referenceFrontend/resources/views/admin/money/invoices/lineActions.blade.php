{{--
    A line's acts on the admin's invoice page (admin.money.invoices.show), drawn by the invoice document in
    its last column, which is not printed: Adjust, drawn disabled where the person may not adjust the
    invoice, opening its form in a modal, which redraws the page's parts once saved (ShowInvoice::DETAILS).
--}}
<x-permitted-action operation="createInvoiceAdjustment" label="Adjust" testid="adjustLine" small>
    <x-button small :href="route('admin.invoices.adjust', ['invoiceId' => $invoice->id, 'lineId' => $line->id, ...$kept])" :of="$line->words" modal :target="\App\Http\Controllers\Admin\Money\Invoices\ShowInvoice::DETAILS" testid="adjustLine">Adjust</x-button>
</x-permitted-action>
