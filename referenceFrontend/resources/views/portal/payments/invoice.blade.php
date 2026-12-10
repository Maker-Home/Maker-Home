{{--
    One of the member's invoices (App\Http\Controllers\Portal\Payments\ShowInvoice, PAY-13, POR-6), under
    Billing. The head: the way back to Billing, the invoice by its reference, and in its line where it stands,
    with Overdue beside it where it is, in the words of the invoice document; at the right Print, drawn hidden
    and shown by public/assets/invoice.js, and while it is owed on ($owed) the forms that pay it, the same as
    the Billing page's To pay card (portal.payments.payForms), which carry back that they were sent from here.
    Under the head, and not printed: a refusal of those forms, and for an invoice that passed to this person
    from the household's former payer ($invoice->reassigned), the line that says so. Then the invoice document
    (<x-feature::billing.invoice-document>), alone at the reading width, which is what prints. Every form works with script
    switched off; Print needs script, and the browser's own Print does the same.
--}}
@use('App\Http\Controllers\Portal\Payments\ShowPayments')
@use('App\Support\Admin\MoneyWords')
@php
    $title = 'Invoice '.$invoice->reference;
@endphp
<x-layouts.portal :title="$title" width="reading">
    <x-slot:scripts>
        <link rel="stylesheet" href="/assets/invoice.css?v={{ (int) filemtime(public_path('assets/invoice.css')) }}">
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/invoice.js?v={{ (int) filemtime(public_path('assets/invoice.js')) }}" defer></script>
    </x-slot:scripts>
    <x-page-header :title="$title" :back="route('portal.payments')" back-label="Billing">
        <x-status :tone="MoneyWords::invoiceTone($invoice->state)" data-testid="invoiceState">{{ MoneyWords::invoiceState($invoice->state) }}</x-status>
        @if ($invoice->overdue)
            <x-status tone="danger" data-testid="overdue">Overdue</x-status>
        @endif
        <x-slot:actions>
            <x-button type="button" data-mh-invoice-print hidden testid="invoicePrint">Print</x-button>
            @if ($owed)
                @include('portal.payments.payForms', ['fromInvoice' => true])
            @endif
        </x-slot:actions>
    </x-page-header>

    <div class="mh-invoice-screen">
        @if (ShowPayments::payRefusal($faults) !== null)
            <x-refusal :refusal="ShowPayments::payRefusal($faults)" />
        @endif
        @if ($invoice->reassigned)
            <p class="text-secondary" data-testid="invoiceReassigned">Raised for the household's former payer. You owe it since you became the payer.</p>
        @endif
    </div>

    <x-feature::billing.invoice-document :invoice="$invoice" />
</x-layouts.portal>
