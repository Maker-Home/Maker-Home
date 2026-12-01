{{--
    One charge (App\Http\Controllers\Admin\Money\Payments\ShowCharge, PAY-16, ADM-1), a record's page with
    no field of its own, under its head (<x-record-head>, the part #chargeHead), which stays in view: the way
    back and stepping ($steps), its amount and whose card, and in the head's line where it stands, in its
    tone; a charge of a purchase whose buyer is not on record yet names no person, and says so with what it
    was for. It has no Save. A charge stuck at the payment company, or one a later report of the payment
    company contradicts ($needsSettling), offers Settle manually in More, its form in a modal, drawn disabled
    for a person who may not settle charges by hand. $charge is as read.

    Under the head, in the part #chargeActs: that no person is on it yet, what a later report says, and
    while it waits for its outcome that it waits, with Check again, which reads the page as it was opened
    ($kept) again and redraws every part in place, or why it failed, or that it was dropped. Then the part #chargeFacts holds the page's one
    section, Charge, so the head draws no links: the summary, which leads to the payment it made once
    settled, beside what it pays, by invoice.

    Settle manually's save redraws the page in place (public/assets/parts.js), naming its parts, each drawn
    always, the head first (ShowCharge::HEAD).
--}}
@use('App\ApiClient\PaymentsChargeState')
@use('App\Support\Admin\MoneyWords')
@php
    $amount = MoneyWords::money($charge->amount);
    $whose = $charge->payer === null ? 'a buyer not yet on record' : $charge->payer->name.'\'s card';
    $title = 'Charge of '.$amount.' to '.$whose;
    $tone = MoneyWords::chargeTone($charge->state);
@endphp
<x-layouts.admin :title="'Charge of '.$amount">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$title" :steps="$steps" part="chargeHead" :tone="$tone">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="chargeState">{{ MoneyWords::chargeState($charge->state) }}</x-status>
        </x-slot:line>
        @if ($needsSettling)
            <x-slot:actions>
                <x-dropdown.item :href="route('admin.charges.settle', ['chargeId' => $charge->id, ...$kept])" modal :target="\App\Http\Controllers\Admin\Money\Payments\ShowCharge::HEAD" testid="settleCharge" operation="settleChargeByHand">Settle manually</x-dropdown.item>
            </x-slot:actions>
        @endif
    </x-record-head>

    <div class="mh-record">
        <div id="chargeActs" data-mh-part>
            @if ($charge->payer === null)
                <x-alert tone="info" data-testid="noPayer">
                    No person is on this charge yet. It is for {{ $charge->description }}, bought by someone who is not on record: they are added once the charge succeeds. Settled as charged, what they bought is given; settled as not charged, the purchase expires and frees what it held.
                </x-alert>
            @endif
            @if ($charge->reportedOutcome !== null)
                <x-alert tone="danger" data-testid="reportedOutcome">
                    {{ MoneyWords::reported($charge->reportedOutcome, false) }} Look at the payment company's own records, then settle it manually.
                </x-alert>
            @endif
            @if (MoneyWords::chargeWaits($charge->state))
                <x-alert tone="info" data-testid="chargeWaits">
                    The payment company has not answered yet. Nothing needs charging again. <a href="{{ route('admin.charges.show', ['chargeId' => $charge->id, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Money\Payments\ShowCharge::HEAD }}">Check again</a>
                    @if ($charge->stuck)
                        <div class="mt-1" data-testid="stuck">It has waited longer than it should. Look at the payment company's own records, then settle it manually.</div>
                    @endif
                </x-alert>
            @elseif ($charge->state === PaymentsChargeState::Failed && $charge->failureReason !== null)
                <x-alert tone="danger" role="status" data-testid="failure">Nothing was charged. {{ MoneyWords::failure($charge->failureReason) }}</x-alert>
            @elseif ($charge->state === PaymentsChargeState::Dropped)
                <x-alert tone="neutral" data-testid="dropped">Nothing was charged, and it will not be sent: what it was for no longer needs it.</x-alert>
            @endif
        </div>

        <div id="chargeFacts" data-mh-part>
            <x-record-section id="chargeSection" title="Charge" testid="sectionCharge">
                <x-card title="What it pays" id="linesTitle" flush testid="chargeLines" :level="3">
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
                <x-slot:side>
                    <x-card title="Summary" id="summaryTitle" testid="summary" :level="3">
                        <dl class="mb-0">
                            <dt>Amount</dt><dd data-testid="amount">{{ $amount }}</dd>
                            <dt>Whose card</dt><dd>@if ($charge->payer !== null)<x-person-link :id="$charge->payer->id" :name="$charge->payer->name" data-testid="payer" />@else<span data-testid="payer">No one on record yet</span>@endif</dd>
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
            </x-record-section>
        </div>
    </div>
</x-layouts.admin>
