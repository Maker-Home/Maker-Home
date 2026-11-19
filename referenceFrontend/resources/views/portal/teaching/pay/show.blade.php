{{--
    Your pay (App\Http\Controllers\Portal\Teaching\Pay\ShowPay, INS-7): the signed-in instructor's own pay.
    Every amount is one the server answered, each currency apart (PayWords::amounts()), and nothing is
    added up here.

    The part #payFigures: "Waiting for approval", "Approved, not paid" and "Paid in {year}" ($figures,
    readPersonInstructorPay), and the year chooser ($years, this year first; $year chosen), a form sent with
    GET that redraws the figures and the classes of the year in place (ShowPay::YEAR), the pages of the
    other lists kept in it.

    The part #payEarnings: the person's lines ($earnings, listPersonInstructorEarnings), a page at a time
    in the server's order, each its own anchor (`earning-` and its id), with Class, Worked from (the words
    of the treasurer's page, EarningWords), Amount, Status (Waiting, Approved, "Paid {date}") and Question.
    A line with no question, or whose last question is answered, offers Ask about this, which opens its
    form in a modal (portal.teaching.pay.ask) carrying the page and the year, and redraws this part when
    it closes. An open question says "Asked {date}. The treasurer will answer here." An answered one says
    "The treasurer answered: {answer}" under the line's words, and Ask about this again. Ask about this is
    the instructor's own act on their own line and is never drawn disabled.

    The part #payTaught: the classes taught in the year ($taught, listPersonTaughtEvents), each its title,
    then each meeting: Meeting (its day), Scheduled (start to end) and, for a class paid by the hours taught
    ($class->timed), Started and Ended, each "Not recorded. The scheduled time stands." where the server
    gives none; a class not timed has no such columns. Then "Earned", "Approved so far" (paid lines among
    them, as the server counts it, so it is never added to what was paid) and "Paid so far".

    The part #payPayments: the payments made to the person ($payments, listPersonInstructorPayments), Date
    paid, Method, Reference and Amount, a voided one marked Voided.

    Each list pages by its own cursor (<x-admin.pager>), redrawing its own part. A read the API refused is
    shown in its card, in the server's words.
--}}
@use('App\Http\Controllers\Admin\InstructorPay\EarningWords')
@use('App\Http\Controllers\Admin\InstructorPay\InstructorPaymentWords')
@use('App\Http\Controllers\Portal\Teaching\Pay\PayWords')
@use('App\Http\Controllers\Portal\Teaching\Pay\ShowPay')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\MoneyWords')
@php
    $kept = array_filter([ShowPay::CURSOR => $cursor, ShowPay::YEAR_FIELD => $year === $years[0] ? null : (string) $year]);
    $otherPages = array_filter([ShowPay::CURSOR => request()->query(ShowPay::CURSOR), ShowPay::PAYMENTS_CURSOR => request()->query(ShowPay::PAYMENTS_CURSOR)], static fn (mixed $value): bool => is_string($value) && $value !== '');
@endphp
<x-layouts.portal :title="$title">
    <x-page-header :title="$title" />
    @include('admin.shared.done')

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
            <button type="submit" class="btn btn-outline-primary" data-testid="payYearShow">Show</button>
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
                <dd class="col-5 col-md-8 mb-0" data-testid="payPaidInYear">{{ PayWords::amounts($figures->paidInYear) }}</dd>
            </dl>
        @endif
    </x-card>

    <x-card title="Earnings" id="payEarningsTitle" part="payEarnings" testid="payEarnings" flush>
        @if ($earningsRefused !== null)
            <div class="card-body"><x-refusal :refusal="$earningsRefused" /></div>
        @elseif ($earnings === null || $earnings->items === [])
            <div class="card-body"><x-empty icon="inbox" testid="payNoEarnings">You have no earnings yet.</x-empty></div>
        @else
            <x-table label="Your earnings" :headings="['Class', 'Worked from', 'Amount', 'Status', 'Question']">
                @foreach ($earnings->items as $line)
                    <tr id="earning-{{ $line->id }}" data-testid="payEarning">
                        <td data-testid="earningClass">{{ $line->event->title }}</td>
                        <td data-testid="workedFrom">{{ EarningWords::workedFrom($line) }}</td>
                        <td data-testid="earningAmount">{{ EarningWords::amount($line) }}</td>
                        <td data-testid="earningStatus">{{ EarningWords::status($line) }}</td>
                        <td data-testid="earningQuestion">
                            @if (EarningWords::questionOpen($line->question))
                                <span data-testid="questionAsked">{{ PayWords::asked($line->question, $zone) }} {{ PayWords::WILL_ANSWER }}</span>
                            @else
                                @if ($line->question !== null)
                                    <p class="mb-2" data-testid="questionAnswered">The treasurer answered: {{ $line->question->answer }}</p>
                                @endif
                                <a class="btn btn-sm btn-outline-primary" href="{{ route('portal.teaching.pay.ask', ['instructorEarningId' => $line->id, ...$kept]) }}" data-mh-modal data-mh-target="payEarnings" data-testid="askAboutLine">{{ $line->question === null ? 'Ask about this' : 'Ask about this again' }}<span class="visually-hidden">: {{ $line->event->title }}, {{ EarningWords::amount($line) }}</span></a>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager target="payEarnings" :cursor="$earnings->nextCursor" :name="ShowPay::CURSOR" label="Pages of your earnings" footer />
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
                    <h3 class="card-title mb-2" id="taught-{{ $class->event->id }}">{{ $class->event->title }}</h3>
                    <x-table :label="'Meetings of '.$class->event->title" :headings="$class->timed ? ['Meeting', 'Scheduled', 'Started', 'Ended'] : ['Meeting', 'Scheduled']">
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
            <x-admin.pager target="payTaught" :cursor="$taught->nextCursor" :name="ShowPay::TAUGHT_CURSOR" label="Pages of the classes taught" footer />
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
                        <td>{{ MembershipWords::day($payment->paidOn) }}@if ($payment->void !== null) <span class="badge bg-secondary-lt ms-1" data-testid="paymentVoided">Voided</span>@endif</td>
                        <td>{{ MoneyWords::outsideMethod($payment->method) }}</td>
                        <td>{{ $payment->reference ?? '—' }}</td>
                        <td data-testid="paymentAmount">{{ InstructorPaymentWords::amount($payment) }}</td>
                    </tr>
                @endforeach
            </x-table>
            <x-admin.pager target="payPayments" :cursor="$payments->nextCursor" :name="ShowPay::PAYMENTS_CURSOR" label="Pages of the payments" footer />
        @endif
    </x-card>
</x-layouts.portal>
