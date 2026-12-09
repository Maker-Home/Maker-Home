{{--
    Your pay (App\Http\Controllers\Portal\Teaching\Pay\ShowPay, INS-7): the signed-in instructor's own pay.
    Every amount is one the server answered, each currency apart (PayWords::amounts()), and nothing is
    added up here.

    The part #payFigures: "Waiting for approval", "Approved, not paid" and "Paid in {year}" ($figures,
    readPersonInstructorPay), under it "of which reimbursements" where any of it reimbursed supplies (PAY-78), and the year chooser ($years, this year first; $year chosen), a form sent with
    GET that redraws the figures and the classes of the year in place (ShowPay::YEAR), the pages of the
    other lists kept in it.

    The part #payEarnings: the person's lines ($earnings, listPersonInstructorEarnings), a page at a time
    in the server's order, each its own anchor (`earning-` and its id), with Class, Type (Pay, a correction,
    or Reimbursement, EarningWords::type with the lines of the page, $read), Worked from (the words of the
    treasurer's page, EarningWords), Amount and Status (Waiting, Approved, "Paid {date}").

    The part #payTaught: the classes taught in the year ($taught, listPersonTaughtEvents), each its title,
    leading to the class's card, where a reimbursement is asked for (portal.teaching.class), then each meeting: Meeting (its day), Scheduled (start to end) and, for a class paid by the hours taught
    ($class->timed), Started and Ended, each "Not recorded. The scheduled time stands." where the server
    gives none; a class not timed has no such columns. Then "Earned", "Approved so far" (paid lines among
    them, as the server counts it, so it is never added to what was paid) and "Paid so far".

    The part #payPayments: the payments made to the person ($payments, listPersonInstructorPayments), Date
    paid, Method, Reference and Amount, a voided one marked Voided.

    The part #payReimbursements: the person's reimbursement requests ($requests,
    listPersonReimbursementRequests), Class (leading to its card), Amount (with what was approved where less),
    What for, Status (ReimbursementWords) and Reason, the treasurer's.

    Each list pages by its own cursor (<x-admin.pager>), redrawing its own part. A read the API refused is
    shown in its card, in the server's words.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPaymentWords')
@use('App\Http\Controllers\Portal\Teaching\Pay\PayWords')
@use('App\Http\Controllers\Portal\Teaching\Pay\ShowPay')
@use('App\Support\InstructorPay\ReimbursementWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $otherPages = array_filter([ShowPay::CURSOR => request()->query(ShowPay::CURSOR), ShowPay::PAYMENTS_CURSOR => request()->query(ShowPay::PAYMENTS_CURSOR), ShowPay::REIMBURSEMENTS_CURSOR => request()->query(ShowPay::REIMBURSEMENTS_CURSOR)], static fn (mixed $value): bool => is_string($value) && $value !== '');
@endphp
<x-layouts.portal :title="$title">
    <x-page-header :title="$title" />

    <x-card title="Pay" id="payFiguresTitle" part="payFigures" testid="payFigures">
        <form method="get" action="{{ route('portal.teaching.pay') }}" class="d-flex flex-wrap align-items-end gap-2 mb-3" aria-label="Choose the year" data-testid="payYearForm" data-mh-target="payFigures payTaught">
            @foreach ($otherPages as $field => $value)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endforeach
            <div>
                <label class="form-label" for="payYear">Year</label>
                <select class="form-select" id="payYear" name="{{ ShowPay::YEAR_FIELD }}" data-testid="payYear">
                    @foreach ($years as $offered)
                        <option value="{{ $offered }}" @selected($offered === $year)>{{ $offered }}</option>
                    @endforeach
                </select>
            </div>
            <x-button testid="payYearShow">Show</x-button>
        </form>
        @if ($figuresRefused !== null)
            <x-refusal :refusal="$figuresRefused" />
        @elseif ($figures !== null)
            <dl class="row mb-0">
                <dt class="col-7 col-md-4">Waiting for approval</dt>
                <dd class="col-5 col-md-8" data-testid="payWaiting">{{ PayWords::amounts($figures->waiting) }}</dd>
                <dt class="col-7 col-md-4">Approved, not paid</dt>
                <dd class="col-5 col-md-8" data-testid="payDue">{{ PayWords::amounts($figures->due) }}</dd>
                <dt class="col-7 col-md-4">Paid in {{ $year }}</dt>
                <dd @class(['col-5 col-md-8', 'mb-0' => $figures->reimbursedInYear === []]) data-testid="payPaidInYear">{{ PayWords::amounts($figures->paidInYear) }}</dd>
                @if ($figures->reimbursedInYear !== [])
                    <dt class="col-7 col-md-4 fw-normal text-secondary">of which reimbursements</dt>
                    <dd class="col-5 col-md-8 mb-0 text-secondary" data-testid="payReimbursedInYear">{{ PayWords::amounts($figures->reimbursedInYear) }}</dd>
                @endif
            </dl>
        @endif
    </x-card>

    <x-card title="Earnings" id="payEarningsTitle" part="payEarnings" testid="payEarnings" flush>
        @if ($earningsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$earningsRefused" /></div>
        @elseif ($earnings === null || $earnings->items === [])
            <div class="card-body"><x-empty icon="inbox" testid="payNoEarnings">You have no earnings yet.</x-empty></div>
        @else
            <x-table label="Your earnings" :headings="['Class', 'Type', 'Worked from', 'Amount', 'Status']">
                @foreach ($earnings->items as $line)
                    <tr id="earning-{{ $line->id }}" data-testid="payEarning">
                        <td data-testid="earningClass">{{ $line->event?->name ?? 'Reimbursement: '.($line->reimbursementRequest->name ?? '') }}</td>
                        <td data-testid="earningType">{{ EarningWords::type($line, $read) }}</td>
                        <td data-testid="workedFrom">{{ EarningWords::workedFrom($line) }}</td>
                        <td data-testid="earningAmount">{{ EarningWords::amount($line) }}</td>
                        <td data-testid="earningStatus">{{ EarningWords::status($line) }}</td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager target="payEarnings" :list="$earnings" :cursor="$earnings->nextCursor" :name="ShowPay::CURSOR" label="Pages of your earnings" footer />
        @endif
    </x-card>

    <x-card title="Classes taught in {{ $year }}" id="payTaughtTitle" part="payTaught" testid="payTaught" flush>
        @if ($taughtRefused !== null)
            <div class="card-body"><x-refusal :refusal="$taughtRefused" /></div>
        @elseif ($taught === null || $taught->items === [])
            <div class="card-body"><x-empty icon="calendar-event" testid="payNoClasses">No classes taught in {{ $year }}.</x-empty></div>
        @else
            @foreach ($taught->items as $class)
                <section class="card-body border-bottom" aria-labelledby="taught-{{ $class->event->id }}" data-testid="taughtClass">
                    <h3 class="card-title mb-2" id="taught-{{ $class->event->id }}"><a href="{{ route('portal.teaching.class', ['eventId' => $class->event->id]) }}" data-testid="taughtClassLink">{{ $class->event->name }}</a></h3>
                    <x-table :label="'Meetings of '.$class->event->name" :headings="$class->timed ? ['Meeting', 'Scheduled', 'Started', 'Ended'] : ['Meeting', 'Scheduled']">
                        @foreach ($class->meetings as $meeting)
                            @php($words = PayWords::meeting($meeting, $zone))
                            <tr data-testid="taughtMeeting">
                                <td>{{ $words['day'] }}</td>
                                <td>{{ $words['scheduled'] }}</td>
                                @if ($class->timed)
                                    <td data-testid="meetingStarted">{{ $words['started'] }}</td>
                                    <td data-testid="meetingEnded">{{ $words['ended'] }}</td>
                                @endif
                            </tr>
                        @endforeach
                    </x-table>
                    <dl class="row mt-2 mb-0">
                        <dt class="col-5 col-md-3">Earned</dt>
                        <dd class="col-7 col-md-9" data-testid="taughtEarned">{{ PayWords::amounts($class->earned) }}</dd>
                        <dt class="col-5 col-md-3">Approved so far</dt>
                        <dd class="col-7 col-md-9" data-testid="taughtApproved">{{ PayWords::amounts($class->approved) }}</dd>
                        <dt class="col-5 col-md-3">Paid so far</dt>
                        <dd class="col-7 col-md-9 mb-0" data-testid="taughtPaid">{{ PayWords::amounts($class->paid) }}</dd>
                    </dl>
                </section>
            @endforeach
            <x-admin.pager target="payTaught" :list="$taught" :cursor="$taught->nextCursor" :name="ShowPay::TAUGHT_CURSOR" label="Pages of the classes taught" footer />
        @endif
    </x-card>

    <x-card title="Payments" id="payPaymentsTitle" part="payPayments" testid="payPayments" flush>
        @if ($paymentsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$paymentsRefused" /></div>
        @elseif ($payments === null || $payments->items === [])
            <div class="card-body"><x-empty icon="inbox" testid="payNoPayments">No payments made to you yet.</x-empty></div>
        @else
            <x-table label="Payments to you" :headings="['Date paid', 'Method', 'Reference', 'Amount']">
                @foreach ($payments->items as $payment)
                    <tr data-testid="payPayment">
                        <td>{{ MembershipWords::day($payment->paidOn) }}@if ($payment->void !== null) <x-status tone="neutral" class="ms-1" data-testid="paymentVoided">Voided</x-status>@endif</td>
                        <td>{{ MoneyWords::outsideMethod($payment->method) }}</td>
                        <td>{{ $payment->reference ?? '—' }}</td>
                        <td data-testid="paymentAmount">{{ InstructorPaymentWords::amount($payment) }}</td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager target="payPayments" :list="$payments" :cursor="$payments->nextCursor" :name="ShowPay::PAYMENTS_CURSOR" label="Pages of the payments" footer />
        @endif
    </x-card>

    <x-card title="Reimbursements" id="payReimbursementsTitle" part="payReimbursements" testid="payReimbursements" flush>
        @if ($requestsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$requestsRefused" /></div>
        @elseif ($requests === null || $requests->items === [])
            <div class="card-body"><x-empty icon="inbox" testid="payNoReimbursements">You have asked for no reimbursements. Ask for one from Billing or a class's card.</x-empty></div>
        @else
            <x-table label="Your reimbursement requests" :headings="['Class', 'Amount', 'What for', 'Status', 'Reason']">
                @foreach ($requests->items as $asked)
                    <tr data-testid="payReimbursement">
                        <td>@if ($asked->event !== null)<a href="{{ route('portal.teaching.class', ['eventId' => $asked->event->id]) }}">{{ $asked->event->name }}</a>@else—@endif</td>
                        <td data-testid="reimbursementAmount">{{ ReimbursementWords::amount($asked) }}</td>
                        <td>{{ $asked->description }}</td>
                        <td data-testid="reimbursementState">{{ ReimbursementWords::state($asked) }}</td>
                        <td data-testid="reimbursementReason">{{ $asked->reason ?? '—' }}</td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager target="payReimbursements" :list="$requests" :cursor="$requests->nextCursor" :name="ShowPay::REIMBURSEMENTS_CURSOR" label="Pages of your reimbursement requests" footer />
        @endif
    </x-card>
</x-layouts.portal>
