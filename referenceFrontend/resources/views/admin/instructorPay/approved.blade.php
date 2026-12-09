{{--
    The Approved tab of the treasurer's page of instructor pay
    (App\Http\Controllers\Admin\InstructorPay\ShowApprovedEarnings, INS-6): one card for each instructor and
    currency owed approved lines not paid yet ($due, in the API's order), titled with the instructor,
    leading to their admin page, and the amount the server answers. Each line is its own anchor
    (`earning-` and its id), so a task leads to it: its class, leading to the class's page, what it
    was worked from (EarningWords) and its amount. Where the server says the total can be paid, each line
    has a box, ticked to start with, and Record payment opens the payment's form in a modal with the lines
    ticked: the boxes belong to its form, which is sent with GET, so with script off it is the form's own
    page. The figure owed in all under the lines is the server's and does not follow the boxes. Where the total cannot
    be paid, the card says what the lines come to and offers nothing. Record payment and the boxes are
    drawn disabled, with the kit's sentence, for a person who may not record a payment
    ($mayRecord). A line's type is under Type (EarningWords::type): a reimbursement line of an approved request
    ($voidable, the request by the line's id) carries Void, opening the one void's form in a modal
    (admin.reimbursements.void), marked as opened from here so it comes back here, drawn disabled for a person who
    may not void one (PAY-77). A reimbursement line that names no class says what it was for in place of the class
    (EarningWords::about). The tab holds the cards of people owed a line on a class; a person owed reimbursements
    that name no class alone is paid from the page Reimbursements' To pay tab. The cards are
    the part #approvedList, which a payment recorded redraws in place.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPayTabs')
@use('App\Http\Controllers\Admin\Reimbursements\ReimbursementsTabs')
@use('App\Support\Admin\MoneyAmount')
@php
    $boxesOff = ! $mayRecord;
@endphp
<x-layouts.admin :title="InstructorPayTabs::TITLE">
    @include('admin.instructorPay.head')

    <x-tab-panel>
        <div id="approvedList" data-mh-part data-testid="approved">
            <h2 class="visually-hidden" id="approvedTitle">Approved</h2>
            @if ($due === [])
                <div class="card"><x-empty icon="inbox" testid="nobodyOwed">Nobody is owed anything.</x-empty></div>
            @else
                @foreach ($due as $owed)
                    @php
                        $key = $owed->instructor->id.'-'.$owed->amount->currency;
                        $total = MoneyAmount::shown($owed->amount->amount, $owed->amount->currency);
                        $voids = array_filter($owed->earnings, static fn ($line): bool => isset($voidable[$line->id]));
                        $headings = [...($owed->payable ? ['Pay'] : []), 'Class', 'Type', 'Worked from', 'Amount', ...($voids !== [] ? ['Actions'] : [])];
                    @endphp
                    <section class="card mb-3" id="due-{{ $key }}" aria-labelledby="due-{{ $key }}-title" data-testid="dueCard">
                        <div class="card-header">
                            <h3 class="card-title" id="due-{{ $key }}-title"><x-person-link :person="$owed->instructor" data-testid="dueInstructor" size="md" />: <span data-testid="dueAmount">{{ $total }}</span></h3>
                        </div>
                        <x-table :label="'Pay approved for '.$owed->instructor->name" :headings="$headings" :actions="$voids !== []">
                            @foreach ($owed->earnings as $line)
                                <tr id="earning-{{ $line->id }}" data-testid="dueLine">
                                    @if ($owed->payable)
                                        <td>
                                            <input class="form-check-input" type="checkbox" name="earnings[]" value="{{ $line->id }}" checked
                                                   form="pay-{{ $key }}" @disabled($boxesOff)
                                                   aria-label="Pay {{ EarningWords::about($line) }}, {{ EarningWords::amount($line) }}" data-testid="payLine">
                                        </td>
                                    @endif
                                    <td>@if ($line->event !== null)<a href="{{ route('admin.events.show', ['eventId' => $line->event->id]) }}" data-testid="dueClass">{{ $line->event->name }}</a>@else<span data-testid="dueClass">{{ EarningWords::about($line) }}</span>@endif</td>
                                    <td data-testid="earningType">{{ EarningWords::type($line, []) }}</td>
                                    <td data-testid="workedFrom">{{ EarningWords::workedFrom($line) }}</td>
                                    <td data-testid="earningAmount">{{ EarningWords::amount($line) }}</td>
                                    @if ($voids !== [])
                                        <td>
                                            @if (isset($voidable[$line->id]))
                                                <x-permitted-action operation="voidReimbursementRequest" label="Void" testid="voidReimbursement" small>
                                                    <x-button small :href="route('admin.reimbursements.voidForm', ['reimbursementRequestId' => $voidable[$line->id], ReimbursementsTabs::FROM => ReimbursementsTabs::FROM_INSTRUCTOR_PAY])" :of="'the reimbursement for '.EarningWords::about($line)" modal target="approvedList" testid="voidReimbursement">Void</x-button>
                                                </x-permitted-action>
                                            @endif
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </x-table>
                        <div class="card-body">
                            @if ($owed->payable)
                                <p class="mb-1"><strong>Owed in all:</strong> <span data-testid="dueTotal">{{ $total }}</span></p>
                                <p class="text-secondary">The payment is the total of the lines ticked.</p>
                                <x-permitted-action operation="recordInstructorPayment" label="Record payment" testid="recordPayment">
                                    <form method="get" action="{{ route('admin.instructorPay.payment', ['personId' => $owed->instructor->id]) }}" id="pay-{{ $key }}" data-mh-modal data-mh-target="approvedList">
                                        <x-button variant="primary" :of="'to '.($owed->instructor->name)" testid="recordPayment">Record payment</x-button>
                                    </form>
                                </x-permitted-action>
                            @else
                                <p class="mb-0" data-testid="nothingToPay">Nothing to pay: the lines come to {{ $total }}.</p>
                            @endif
                        </div>
                    </section>
                @endforeach
            @endif
        </div>
    </x-tab-panel>
</x-layouts.admin>
