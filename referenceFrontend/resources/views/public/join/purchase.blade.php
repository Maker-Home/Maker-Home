{{--
    The page of one joining (App\Http\Controllers\Public\Join\ShowJoining), at the reading width, drawn by
    where the purchase stands. Open: the steps, a refusal of the last press in the server's words (an
    address on file adds the way to sign in), what is paid line by line with each line's discounts and
    taxes and the total, a donation added as "Donation: {item name}", then, while no payment is under way, the discount code (<x-feature::billing.discount-code>)
    and under it the donation line (<x-feature::billing.donation-line>), by when to finish,
    each agreement signed or with the way to its page, and for a visitor the address the confirmation goes
    to with "Edit"; once all are signed the one button that pays or finishes, with the check (<x-feature::signIn.challenge>) in its form while payments ask one
    and the ways to pay offered for the purchase where there is more than one ($payChoice, <x-feature::billing.pay-with>); while payments cannot be taken it says so instead; then "Choose
    another plan", which lets this joining go and goes back to the plans. Completed: a member now, that the
    receipt is on its way where something was paid, by card or with their credit, and what
    comes next, with "Done", which forgets the joining in this browser. Expired or canceled: nothing was
    charged, and the way to start again. Unfulfilled: the payment was taken and the membership could not be
    started, in the server's words, then where the money is as the server says it (RefundWords), with "Done". Every press is a plain form and works with script off. The
    discount code's Apply and Remove, and the donation line's choices and "No donation", act in place: they redraw "What you pay", the card that pays,
    and the address's and Choose another plan's forms (ShowJoining::PRICE), so the button's amount follows the server's new total; every other press is a
    step of joining and loads the page. Every form that changes the joining carries the purchase's version tag as
    the page read it (App\Support\Admin\RecordTags), and the parts a press in place redraws hold every such
    form, so the next press sends the tag the change answered.
--}}
@use('App\ApiClient\PurchaseState')
@use('App\ApiClient\RefusalCode')
@use('App\Services\Purchases\RefundWords')
@use('App\Http\Controllers\Public\Join\JoinSteps')
@use('App\Http\Controllers\Public\Join\ShowJoining')
@use('App\Services\Checkout\PurchaseCheckouts')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\Support\Admin\RecordTags')
@use('App\Support\Payments\AmountShown')
@php
    $state = $purchase?->state;
    $refusal = $faults->refusalFor($form);
    $total = $purchase?->price->total;
    // What the card is charged: the total less the buyer's credit that comes off, as the server says (PAY-32).
    $due = $purchase?->amountDue;
    $planPage = $purchase !== null ? route('join.plan', ['planId' => $purchase->subject->id], false) : route('join', [], false);
    $title = match ($state) {
        PurchaseState::Completed => 'You are a member',
        PurchaseState::Expired => 'The time to finish has expired',
        PurchaseState::Canceled => 'This joining was stopped',
        PurchaseState::Unfulfilled => 'Your membership could not be started',
        default => 'Joining',
    };
@endphp
<x-layouts.public :title="$title" width="reading">
    <x-page-header :title="$title">{{ $purchase?->subject->name }}</x-page-header>
    @if ($readRefusal !== null)
        <x-refusal :refusal="$readRefusal" />
    @elseif ($state === PurchaseState::Completed)
        <x-alert tone="success" data-testid="joinDone">{{ match (true) {
            $purchase->price->total->amount === 0 => 'Welcome. Your membership has started.',
            $purchase->amountDue->amount === 0 => 'Welcome. Your membership has started. It was paid with your credit, and your receipt is on its way.',
            default => 'Welcome. Your membership has started, and your receipt is on its way.',
        } }}</x-alert>
        <x-card title="What comes next" id="joinNextTitle" testid="joinNext">
            <ol class="mb-0">
                @unless ($onRecord)
                    <li data-testid="joinSetUpLink">Open the email we sent to {{ $email ?? 'your email address' }}, and press its link to set your password. Then you can sign in.</li>
                @endunless
                <li>Come to an orientation. Your ID is checked there and you are given your access card. Until then the doors and machines do not open for you.</li>
                <li>Member prices and members-only classes are yours now.</li>
            </ol>
            <div class="btn-list mt-3">
                <x-button variant="primary" :href="route('events', [], false)" testid="joinEvents">See classes and events</x-button>
                @if ($onRecord)
                    <x-button variant="soft" :href="route('portal.home', [], false)" testid="joinYourHome">Go to your home page</x-button>
                @endif
            </div>
        </x-card>
        <form method="post" action="{{ route('join.done', ['purchaseId' => $purchase->id], false) }}" class="mt-3" data-testid="joinDoneForm" data-mh-page>
            @csrf
            <x-button variant="soft" testid="joinDoneButton" class="w-100">Done</x-button>
        </form>
    @elseif ($state === PurchaseState::Expired || $state === PurchaseState::Canceled)
        <x-card title="Nothing was charged" id="joinEndedTitle" testid="joinEnded">
            <p>{{ $state === PurchaseState::Expired ? 'Joining has to be finished in time, and this one was not. Start again, and it takes only a few minutes.' : 'This joining was stopped before it was paid. You can start again.' }}</p>
            <x-button variant="primary" :href="$planPage" testid="joinStartAgain">Start again</x-button>
        </x-card>
    @elseif ($state === PurchaseState::Unfulfilled)
        @php($refundWords = RefundWords::of($purchase))
        <x-card title="Your payment is safe" id="joinUnfulfilledTitle" testid="joinUnfulfilled">
            <p @class(['mb-0' => $refundWords === null])>You were charged, but your membership could not be started. {{ $purchase->unfulfilledReason }}</p>
            @if ($refundWords !== null)
                <p class="mb-0" data-testid="joinRefund">{{ $refundWords }}</p>
            @endif
        </x-card>
        <form method="post" action="{{ route('join.done', ['purchaseId' => $purchase->id], false) }}" class="mt-3" data-testid="joinDoneForm" data-mh-page>
            @csrf
            <x-button variant="soft" testid="joinDoneButton" class="w-100">Done</x-button>
        </form>
    @else
        @include('public.join.steps', ['at' => $ready ? JoinSteps::PAY : JoinSteps::details(JoinSteps::purchaseAsks($purchase)), 'signs' => JoinSteps::purchaseAsks($purchase)])
        @if ($refusal !== null)
            <x-refusal :refusal="$refusal" />
            @if ($refusal->knownCode() === RefusalCode::AccountExists)
                <div class="mb-3" data-testid="joinSignInWay">
                    <p>On the sign-in page you can use your password, or have a sign-in link sent to that address. You come back to the plan, and join as yourself.</p>
                    <x-button variant="primary" :href="route('signIn.start', ['returnTo' => $planPage], false)" testid="joinSignIn">Sign in</x-button>
                </div>
            @elseif ($refusal->knownCode() === RefusalCode::PurchaseExpired)
                <p class="mb-3"><x-button variant="primary" :href="$planPage" testid="joinStartAgain">Start again</x-button></p>
            @endif
        @endif
        <x-card title="What you pay" id="joinPriceTitle" testid="joinPrice" part="joinPrice">
            <ul class="list-unstyled mb-2" data-testid="joinLines">
                @foreach ($purchase->price->lines as $line)
                    @include('public.purchases.priceLine', ['line' => $line, 'addedDonation' => true])
                @endforeach
            </ul>
            <p class="fw-bold d-flex justify-content-between mb-2"><span>Total</span><span data-testid="joinTotal">{{ MoneyAmount::shown($total->amount, $total->currency) }}</span></p>
            <x-feature::billing.credit-off :credit="$purchase->creditApplied" :due="$due" testid="join" class="mb-2" />
            @if ($codeOpen)
                <x-feature::billing.discount-code :action="$codeAction" :applied="$purchase->discountCodeApplied" :target="\App\Http\Controllers\Public\Join\ShowJoining::PRICE"
                                 :key="$codeKey" :refusal="$codeRefusal" :start-again="$planPage"
                                 :etag="RecordTags::forForm(request(), ShowJoining::CODE_FORM, $purchase->etag)" />
                @if ($donation !== null)
                    <x-feature::billing.donation-line :line="$donation" :target="\App\Http\Controllers\Public\Join\ShowJoining::PRICE"
                                     :etag="RecordTags::forForm(request(), ShowJoining::DONATION_FORM, $purchase->etag)" />
                @endif
            @elseif ($codeRefusal !== null)
                <div class="mt-3" data-testid="discountCodeRefused"><x-refusal :refusal="$codeRefusal" /></div>
            @endif
            <p class="text-secondary mt-3 mb-0" data-testid="joinFinishBy">Finish by <x-moment :at="$purchase->expiresAt" />. After that, you start again.</p>
        </x-card>
        @if ($purchase->agreements !== [])
            <x-card title="Agreements to sign" id="joinAgreementsTitle" testid="joinAgreements" flush>
                <ul class="list-group list-group-flush">
                    @foreach ($purchase->agreements as $agreement)
                        <li class="list-group-item d-flex justify-content-between align-items-center" data-testid="joinAgreement">
                            <span>{{ $agreement->title }}</span>
                            @if ($agreement->signed)
                                <x-status tone="success" data-testid="joinAgreementSigned">Signed</x-status>
                            @else
                                <x-button variant="primary" small :href="route('join.agreement', ['purchaseId' => $purchase->id, 'documentId' => $agreement->documentId, 'versionNumber' => $agreement->versionNumber], false)" testid="joinAgreementRead">Read and sign</x-button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-card>
        @endif
        <div id="joinEmail" data-mh-part>
        @if ($showsAddress)
            <x-card title="Your email address" id="joinAddressTitle" testid="joinAddress">
                <p data-testid="joinAddressShown">We will send your confirmation to <span class="fw-bold">{{ $email }}</span>. It is the only way to reach your new account.</p>
                <form method="post" action="{{ route('join.address', ['purchaseId' => $purchase->id], false) }}" data-testid="joinChangeAddressForm" data-mh-page>
                    @csrf
                    <x-record-tag :etag="RecordTags::forForm(request(), ShowJoining::FORM, $purchase->etag)" />
                    <x-button variant="soft" testid="joinChangeAddress">Edit</x-button>
                </form>
            </x-card>
        @endif
        </div>
        <x-card title="{{ $due->amount > 0 ? 'Pay' : 'Finish' }}" id="joinPayTitle" testid="joinPay" part="joinPay">
            @if (! $ready)
                <p class="mb-0" data-testid="joinSignFirst">Sign each agreement above first. Then you can pay.</p>
            @elseif ($due->amount === 0)
                <form method="post" action="{{ route('join.completion', ['purchaseId' => $purchase->id], false) }}" data-testid="joinFinishForm" data-mh-page>
                    @csrf
                    <x-record-tag :etag="RecordTags::forForm(request(), ShowJoining::FORM, $purchase->etag)" />
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    <p>{{ $purchase->creditApplied->amount > 0 ? 'Your credit covers it, so there is nothing to pay.' : 'There is nothing to pay.' }}</p>
                    <x-button variant="primary" testid="joinFinish" class="w-100">Finish joining</x-button>
                </form>
            @elseif ($guardRefusal !== null)
                <x-refusal :refusal="$guardRefusal" />
            @elseif ($guardWords !== null)
                <p class="mb-0" data-testid="joinGuard">{{ $guardWords }}</p>
            @else
                <form method="post" action="{{ route('join.checkouts', ['purchaseId' => $purchase->id], false) }}" autocomplete="off" data-testid="joinPayForm" data-mh-page>
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    <input type="hidden" name="{{ PurchaseCheckouts::SHOWN }}" value="{{ AmountShown::field($due) }}">
                    @if ($challenge !== null)
                        <x-feature::signIn.challenge :challenge="$challenge" />
                    @endif
                    <x-feature::billing.pay-with :choice="$payChoice" />
                    <p class="form-hint">You type your card on the next page.@if ($purchase->savesMethod) It is then saved, and your renewals are charged to it.@endif</p>
                    <x-button variant="primary" testid="joinPayButton" class="w-100" :disabled="$challenge !== null" :data-mh-challenge-send="$challenge?->challengeId">Pay {{ MoneyAmount::shown($due->amount, $due->currency) }}</x-button>
                </form>
            @endif
        </x-card>
        <div id="joinAnother" data-mh-part>
            <form method="post" action="{{ route('join.cancellation', ['purchaseId' => $purchase->id], false) }}" class="mt-3" data-testid="joinChooseAnotherForm" data-mh-page>
                @csrf
                <x-record-tag :etag="RecordTags::forForm(request(), ShowJoining::FORM, $purchase->etag)" />
                <x-button variant="soft" testid="joinChooseAnother" class="w-100">Choose another plan</x-button>
            </form>
        </div>
    @endif
</x-layouts.public>
