{{--
    The To pay tab of the treasurer's page Reimbursements
    (App\Http\Controllers\Admin\Reimbursements\ShowReimbursementsToPay, PAY-75, PAY-78, INS-6): one card for each
    person and currency owed approved reimbursement lines not paid yet ($cards, in the API's order), titled with the
    person, leading to their admin page. Each line is its own anchor (`earning-` and its id): its class, or what it
    was for where it names none, and its amount. Where the server says what the person is owed can be paid, each
    line has a box, ticked to start with, and Record payment opens the payment's form in a modal
    (admin.instructorPay.recordPayment, marked as opened from here so it comes back here) with the lines ticked:
    the card's lines and its button are one form, sent with GET, so with script off it is the form's own page. Where every
    line the person is owed is a reimbursement ($card['alone']) the card gives the server's total; where they are
    owed pay beside it, the page adds nothing up and says the payment is the total of the lines ticked. Record
    payment and the boxes are drawn disabled, with the kit's sentence, for a person who may not record a payment
    ($mayRecord). The cards are the part #toPayList, which a payment recorded redraws in place.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
@use('App\Support\Admin\MoneyAmount')
@php
    $boxesOff = ! $mayRecord;
@endphp
<x-layouts.admin :title="ReimbursementsTabs::TITLE">
    @include('admin.reimbursements.head')

    <x-tab-panel>
        <div id="toPayList" data-mh-part data-testid="toPay">
            <h2 class="visually-hidden" id="toPayTitle">To pay</h2>
            @if ($cards === [])
                <div class="card"><x-empty icon="inbox" testid="nobodyToPay">Nobody is owed a reimbursement.</x-empty></div>
            @else
                @foreach ($cards as $card)
                    @php
                        $owed = $card['owed'];
                        $key = $owed->instructor->id.'-'.$owed->amount->currency;
                        $total = MoneyAmount::shown($owed->amount->amount, $owed->amount->currency);
                    @endphp
                    <section class="card mb-3" id="toPay-{{ $key }}" aria-labelledby="toPay-{{ $key }}-title" data-testid="toPayCard">
                        <div class="card-header">
                            <h3 class="card-title" id="toPay-{{ $key }}-title"><x-person-link :person="$owed->instructor" data-testid="toPayPerson" size="md" />@if ($card['alone']): <span data-testid="toPayAmount">{{ $total }}</span>@endif</h3>
                        </div>
                        <form method="get" action="{{ route('admin.instructorPay.payment', ['personId' => $owed->instructor->id]) }}" id="toPay-form-{{ $key }}" data-mh-modal data-mh-target="toPayList">
                            <input type="hidden" name="{{ ReimbursementsTabs::FROM }}" value="{{ ReimbursementsTabs::FROM_REIMBURSEMENTS }}">
                            <x-table :label="'Reimbursements approved for '.$owed->instructor->name" :headings="[...($owed->payable ? ['Pay'] : []), 'For', 'Amount']">
                                @foreach ($card['lines'] as $line)
                                    <tr id="earning-{{ $line->id }}" data-testid="toPayLine">
                                        @if ($owed->payable)
                                            <td>
                                                <x-field :field="'pay-'.$line->id" name="earnings[]" :id="'toPay-line-'.$line->id" :label="'Pay '.EarningWords::about($line).', '.EarningWords::amount($line)" hide-label
                                                         type="checkbox" :value="$line->id" checked :disabled="$boxesOff" testid="payLine" />
                                            </td>
                                        @endif
                                        <td data-testid="toPayFor">{{ $line->reimbursementRequest->name ?? EarningWords::about($line) }}@if ($line->event !== null)<span class="d-block text-secondary small">{{ $line->event->name }}</span>@endif</td>
                                        <td data-testid="toPayLineAmount">{{ EarningWords::amount($line) }}</td>
                                    </tr>
                                @endforeach
                            </x-table>
                            <div class="card-body">
                                @if ($owed->payable)
                                    <p class="text-secondary">The payment is the total of the lines ticked.@unless ($card['alone']) They are also owed pay, which is on the page Instructor pay.@endunless</p>
                                    <x-permitted-action operation="recordInstructorPayment" label="Record payment" testid="recordPayment">
                                        <x-button variant="primary" :of="'to '.($owed->instructor->name)" testid="recordPayment">Record payment</x-button>
                                    </x-permitted-action>
                                @else
                                    <p class="mb-0" data-testid="nothingToPay">Nothing to pay: what they are owed comes to {{ $total }}.</p>
                                @endif
                            </div>
                        </form>
                    </section>
                @endforeach
            @endif
        </div>
    </x-tab-panel>
</x-layouts.admin>
