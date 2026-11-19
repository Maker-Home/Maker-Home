{{--
    One charge (App\Http\Controllers\Admin\Money\Payments\ShowCharge, PAY-16): $charge as read. The header
    names its amount and whose card, with where it stands; a charge of a purchase whose buyer is not on record yet names no person, and says so with what it was for. While it waits for its outcome the page says so
    and offers to check again, a link to itself; once settled it leads to the payment it made, or says why
    it failed. A charge stuck at the payment company says so, and it, or one a later report of the payment
    company contradicts, offers Settle by hand ($needsSettling), its form in a modal, drawn disabled for a person who may not
    settle charges by hand ($maySettle). What it pays is listed by
    invoice.

    Settle manually's save redraws the page in place (public/assets/parts.js), naming its parts, each drawn
    always, the head first (ShowCharge::HEAD): the head (#chargeHead), where the charge stands
    (#chargeActs) and the summary with what it pays (#chargeFacts). Check again is a link to the page.
--}}
@use('App\ApiClient\PaymentsChargeState')
@use('App\Support\Admin\MoneyWords')
@php
    $amount = MoneyWords::money($charge->amount);
    $whose = $charge->payer === null ? 'a buyer not yet on record' : $charge->payer->name.'\'s card';
@endphp
<x-layouts.admin :title="'Charge of '.$amount">
    <div id="chargeHead" data-mh-part>
        <x-page-header :title="'Charge of '.$amount.' to '.$whose">
            <span @class(['badge', 'bg-success-lt' => $charge->state === PaymentsChargeState::Succeeded, 'bg-danger-lt' => $charge->state === PaymentsChargeState::Failed, 'bg-warning-lt' => MoneyWords::chargeWaits($charge->state), 'bg-secondary-lt' => $charge->state === PaymentsChargeState::Dropped || is_string($charge->state)]) data-testid="chargeState">{{ MoneyWords::chargeState($charge->state) }}</span>
            @if ($needsSettling)
                <x-slot:actions>
                    <x-permitted-action :when="$maySettle" label="Settle manually" testid="settleCharge">
                        <a class="btn btn-outline-primary" href="{{ route('admin.charges.settle', ['chargeId' => $charge->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowCharge::HEAD }}" data-testid="settleCharge">Settle manually</a>
                    </x-permitted-action>
                </x-slot:actions>
            @endif
        </x-page-header>
    </div>
    @include('admin.shared.done')
    <div id="chargeActs" data-mh-part>
        @if ($charge->payer === null)
            <div class="alert alert-info" role="status" data-testid="noPayer">
                No person is on this charge yet. It is for {{ $charge->description }}, bought by someone who is not on record: they are added once the charge succeeds. Settled as charged, what they bought is given; settled as not charged, the purchase expires and frees what it held.
            </div>
        @endif
        @if ($charge->reportedOutcome !== null)
            <div class="alert alert-danger" role="alert" data-testid="reportedOutcome">
                {{ MoneyWords::reported($charge->reportedOutcome, false) }} Look at the payment company's own records, then settle it manually.
            </div>
        @endif
        @if (MoneyWords::chargeWaits($charge->state))
            <div class="alert alert-info" role="status" data-testid="chargeWaits">
                The payment company has not answered yet. Nothing needs charging again. <a href="{{ route('admin.charges.show', ['chargeId' => $charge->id]) }}">Check again</a>
                @if ($charge->stuck)
                    <div class="mt-1" data-testid="stuck">It has waited longer than it should. Look at the payment company's own records, then settle it manually.</div>
                @endif
            </div>
        @elseif ($charge->state === PaymentsChargeState::Failed && $charge->failureReason !== null)
            <div class="alert alert-danger" role="status" data-testid="failure">Nothing was charged. {{ MoneyWords::failure($charge->failureReason) }}</div>
        @elseif ($charge->state === PaymentsChargeState::Dropped)
            <div class="alert alert-secondary" role="status" data-testid="dropped">Nothing was charged, and it will not be sent: what it was for no longer needs it.</div>
        @endif
    </div>
    <div id="chargeFacts" data-mh-part>
        <x-split>
            <x-slot:side>
                <x-card title="Summary" id="summaryTitle" testid="summary">
                    <dl class="mb-0">
                        <dt>Amount</dt><dd data-testid="amount">{{ $amount }}</dd>
                        <dt>Whose card</dt><dd>@if ($charge->payer !== null)<a href="{{ route('admin.people.show', ['personId' => $charge->payer->id]) }}" data-testid="payer">{{ $charge->payer->name }}</a>@else<span data-testid="payer">No one on record yet</span>@endif</dd>
                        <dt>On the statement</dt><dd>{{ $charge->description }}</dd>
                        <dt>Ordered</dt><dd><x-moment :at="$charge->orderedAt" /></dd>
                        @if ($charge->orderedByPersonId !== null)
                            <dt>Ordered by</dt><dd><a href="{{ route('admin.people.show', ['personId' => $charge->orderedByPersonId]) }}">The admin who charged it</a></dd>
                        @endif
                        <dt>Settled</dt><dd @class(['mb-0' => $charge->paymentId === null])>@if ($charge->settledAt !== null)<x-moment :at="$charge->settledAt" />@else Not yet @endif</dd>
                        @if ($charge->paymentId !== null)
                            <dt>Payment</dt><dd class="mb-0"><a href="{{ route('admin.payments.show', ['paymentId' => $charge->paymentId]) }}" data-testid="paymentLink">The payment it made</a></dd>
                        @endif
                    </dl>
                </x-card>
            </x-slot:side>
            <x-card title="What it pays" id="linesTitle" flush testid="chargeLines">
                @if ($charge->lines === [])
                    <x-empty testid="noLines">It names no line yet.</x-empty>
                @else
                    <x-table label="What it pays" :headings="['Invoice', 'Amount']">
                        @foreach ($charge->lines as $line)
                            <tr data-testid="chargeLine">
                                <td><a href="{{ route('admin.invoices.show', ['invoiceId' => $line->invoiceId]) }}">The invoice</a></td>
                                <td>{{ MoneyWords::money($line->amount) }}</td>
                            </tr>
                        @endforeach
                    </x-table>
                @endif
            </x-card>
        </x-split>
    </div>
</x-layouts.admin>
