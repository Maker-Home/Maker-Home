{{--
    The invoice document (docs/design.md PAY-13): one invoice laid out as a traditional invoice, the same on
    the admin's invoice page and the member's, and the one part of either page that prints. Its words and
    figures are App\Support\Payments\InvoiceDocument's, worked out from the invoice's read (`invoice`); the
    organization is the one the shell reads (App\Services\Admin\OrganizationTime), so it costs no call.

    Top to bottom: the issuer at the left, the organization's logo (or the header's mark), its name in the
    header's face and its postal address; at the right the word Invoice, the reference, the day it was
    issued, the day it is due, and the stamp, an outlined word in its tone. Then Bill to with the legal name
    the invoice keeps, and the balance due, the document's one big figure, with its line under it. Then the
    admin's reason, where there is one. Then the lines, Description, Period and Amount: under each line's
    words its type, how its price was reached, its voids and amounts waived, and on a partly paid invoice
    what is paid and owed of it. Then the totals, right-aligned, ending in the balance due. Then the payments
    received, each with its day, its receipt, its method and its amount, the receipt a link to its page where
    `paymentLinks` is set (the admin's), and the account credit spent on it as a row of its own, so the rows
    add up to Paid. Then the footer, the reference and the organization's name.

    `actions` names a view drawn for each line in a last column, with `with` and the line as `line` (the
    admin's Adjust); that column is never printed. The document's tables are its own: an invoice's lines and
    totals are a printed form, not a list, so they are not <x-table>, whose rows stack as "heading: value" on
    a phone. On a phone each line keeps its amount beside its words and its period under them, and the
    totals and payments take the whole width. Its stylesheet is public/assets/invoice.css, which the page
    loads, and which holds what is printed.
--}}
@props(['invoice', 'actions' => null, 'with' => [], 'paymentLinks' => false])
@inject('organizationTime', 'App\Services\Admin\OrganizationTime')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $document = new \App\Support\Payments\InvoiceDocument($invoice, $organizationTime->zone());
    $organization = $organizationTime->organization();
    $organizationName = $organizationTime->name();
    $logo = $organization?->logo;
    $address = $organization->postalAddress ?? [];
    $closing = $document->closing();
@endphp
<article {{ $attributes->class(['mh-invoice']) }} aria-labelledby="invoiceDocumentTitle" data-testid="invoiceDocument">
    <div class="mh-invoice__top">
        <div class="mh-invoice__issuer" data-testid="invoiceIssuer">
            @if ($logo !== null)
                <img class="mh-invoice__logo" src="{{ route('organization.logo', ['organizationLogoId' => $logo->id]) }}" alt="" width="{{ $logo->width }}" height="{{ $logo->height }}">
            @else
                <span class="mh-header__mark mh-invoice__mark" aria-hidden="true"></span>
            @endif
            <div>
                <p class="mh-invoice__name">{{ $organizationName }}</p>
                @if ($address !== [])
                    <address class="mh-invoice__address" data-testid="invoiceAddress">
                        @foreach ($address as $addressLine)
                            {{ $addressLine }}@unless ($loop->last)<br>@endunless
                        @endforeach
                    </address>
                @endif
            </div>
        </div>
        <div class="mh-invoice__heading">
            <h2 class="mh-card__title" id="invoiceDocumentTitle">Invoice</h2>
            <p class="mh-invoice__reference" data-testid="invoiceReference">{{ $invoice->reference }}</p>
            <dl class="mh-invoice__dates">
                <dt>Date issued</dt><dd data-testid="invoiceIssued"><x-moment :at="$invoice->raisedAt" day /></dd>
                <dt>Due</dt><dd data-testid="invoiceDue">{{ MembershipWords::day($invoice->dueOn) }}</dd>
            </dl>
            <p class="mh-invoice__stamp mh-invoice__stamp--{{ $document->stampTone()->value }}" data-testid="invoiceStamp">{{ $document->stamp() }}</p>
        </div>
    </div>

    <div class="mh-invoice__middle">
        <div>
            <p class="mh-invoice__label">Bill to</p>
            <p class="mh-invoice__bill-to" data-testid="invoiceBillTo">{{ $document->billTo() }}</p>
        </div>
        <div class="mh-invoice__balance">
            <p class="mh-invoice__label">Balance due</p>
            <p class="mh-invoice__balance-figure" data-testid="invoiceBalance">{{ $document->balanceDue() }}</p>
            <p @class(['mh-invoice__due-line', 'mh-invoice__due-line--danger' => $document->dueTone() === \App\Enums\Tone::Danger]) data-testid="invoiceDueLine">{{ $document->dueLine() }}</p>
        </div>
    </div>

    @if ($invoice->reason !== null)
        <div class="mh-invoice__note" data-testid="invoiceNote">
            <p class="mh-invoice__label">Note</p>
            <p class="mb-0">{{ $invoice->reason }}</p>
        </div>
    @endif

    <table class="mh-invoice__lines" aria-label="Lines of invoice {{ $invoice->reference }}">
        <thead>
            <tr>
                <th scope="col">Description</th>
                <th scope="col" class="mh-invoice__period">Period</th>
                <th scope="col" class="mh-invoice__figure">Amount</th>
                @if ($actions !== null)
                    <th scope="col" class="mh-invoice__act"><span class="visually-hidden">Actions</span></th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($document->lines() as $shown)
                <tr data-testid="invoiceLine">
                    <td class="mh-invoice__description">
                        {{ $shown['words'] }}
                        @foreach ($shown['details'] as $detail)
                            <span class="mh-invoice__detail" data-testid="invoiceLineDetail">{{ $detail }}</span>
                        @endforeach
                    </td>
                    <td class="mh-invoice__period" data-testid="invoiceLinePeriod">{{ $shown['period'] ?? '' }}</td>
                    <td class="mh-invoice__figure" data-testid="invoiceLineAmount">{{ $shown['amount'] }}</td>
                    @if ($actions !== null)
                        <td class="mh-invoice__act">@include($actions, [...$with, 'line' => $shown['line']])</td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="mh-invoice__totals">
        <dl data-testid="invoiceTotals">
            <dt>Subtotal</dt><dd data-testid="invoiceSubtotal">{{ $document->subtotal() }}</dd>
            @foreach ($document->taxes() as $tax)
                <dt>{{ $tax['label'] }}</dt><dd data-testid="invoiceTax">{{ $tax['amount'] }}</dd>
            @endforeach
            <dt class="mh-invoice__total">Total</dt><dd class="mh-invoice__total" data-testid="invoiceTotal">{{ $document->total() }}</dd>
            @foreach ($document->takenOff() as $taken)
                <dt>{{ $taken['label'] }}</dt><dd data-testid="invoiceTakenOff">{{ $taken['amount'] }}</dd>
            @endforeach
            <dt>Paid</dt><dd data-testid="invoicePaid">{{ $document->paid() }}</dd>
            @if ($document->refunded() !== null)
                <dt>Refunded</dt><dd data-testid="invoiceRefunded">{{ $document->refunded() }}</dd>
            @endif
            <dt class="mh-invoice__closing">{{ $closing['label'] }}</dt><dd class="mh-invoice__closing" data-testid="invoiceClosing">{{ $closing['amount'] }}</dd>
        </dl>
    </div>

    <div class="mh-invoice__payments" data-testid="invoicePayments">
        <p class="mh-invoice__label">Payments received</p>
        @if ($invoice->payments === [] && $document->creditApplied() === null)
            <p class="mb-0 text-secondary" data-testid="invoiceNoPayments">None yet.</p>
        @else
            <table aria-label="Payments of invoice {{ $invoice->reference }}">
                <thead>
                    <tr><th scope="col">Date</th><th scope="col">Receipt</th><th scope="col">Method</th><th scope="col" class="mh-invoice__figure">Amount</th></tr>
                </thead>
                <tbody>
                    @foreach ($invoice->payments as $paid)
                        <tr data-testid="invoicePayment">
                            <td>{{ MembershipWords::day($paid->receivedOn) }}</td>
                            <td>@if ($paymentLinks)<a href="{{ route('admin.payments.show', ['paymentId' => $paid->paymentId]) }}">{{ $paid->reference }}</a>@else{{ $paid->reference }}@endif</td>
                            <td>{{ MoneyWords::method($paid->method) }}</td>
                            <td class="mh-invoice__figure">{{ MoneyWords::money($paid->amount) }}</td>
                        </tr>
                    @endforeach
                    @if ($document->creditApplied() !== null)
                        <tr data-testid="invoiceCreditApplied">
                            <td></td>
                            <td></td>
                            <td>Credit applied</td>
                            <td class="mh-invoice__figure">{{ $document->creditApplied() }}</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        @endif
    </div>

    <p class="mh-invoice__foot"><span>Invoice {{ $invoice->reference }}</span><span>{{ $organizationName }}</span></p>
</article>
