{{--
    The checkout page (App\Http\Controllers\Checkout\ShowCheckout): what is paid, then the checkout as it
    stands, in the member's layout for a person signed in ($signedIn) and in the public layout otherwise. Open with fields: the payment company's fields, mounted into the element marked
    data-mh-checkout-fields by the plugin's own script, served from this site with its integrity value,
    and a form that public/assets/checkout.js sends with what the fields gave. Where the controller made a
    nonce, each outside script carries it as nonce and under the attribute the presentation names
    ($nonceAttribute), which the controller has checked is a data- name; the form refuses the
    browser's saved values. Its button shows once the fields are drawn; where they do not load in time,
    or the browser runs no script, the page says so and offers to try again or to go back. Open at the company's own page: a link the payer presses. Pending: a sentence
    and a link that checks again; the card is then a part of the page that public/assets/parts.js reads
    again by itself after $checkAgainSeconds, a set number of times for the checkout, and draws what came
    of it in place, or loads the page whole where the answer leads elsewhere. Settled: what came
    of it, and the way back; a failure offers another try, with the check (<x-challenge>) in its form while
    public checkout asks one. Nothing here is the frontend's own card field.
    A purchase's checkout ($forPurchase) is never drawn paid, since the controller sends the browser back
    to the purchase's page; refused because of where the purchase stands, it says what to do next beside
    the way back (CheckoutWords::purchaseNext).
--}}
@use('App\Services\Checkout\CheckoutWords')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MoneyAmount')
@use('App\ApiClient\CheckoutsState')
@use('App\ApiClient\PaymentPresentationType')
@php
    $presentation = $kept->presentation;
    $state = $checkout?->state;
    $fields = $state === CheckoutsState::Open && $presentation?->type === PaymentPresentationType::Fields && $script !== null;
    $savesOnly = $checkout !== null && $checkout->amount->amount === 0 && $checkout->savesMethod;
    $page = route('checkout.show', ['checkoutId' => $kept->id], false);
@endphp
<x-dynamic-component :component="$signedIn ? 'layouts.portal' : 'layouts.public'" :title="\App\Http\Controllers\Checkout\ShowCheckout::TITLE" width="reading">
    @if ($fields)
        <x-slot:scripts>
            @foreach ($presentation->scripts as $outside)
                <script src="{{ $outside->address }}" @if ($outside->integrity !== null) integrity="{{ $outside->integrity }}" crossorigin="anonymous" @endif @if ($nonce !== null && $nonceAttribute !== null) nonce="{{ $nonce }}" {{ $nonceAttribute }}="{{ $nonce }}" @endif defer></script>
            @endforeach
            <script src="{{ route('checkout.script', ['pluginId' => $checkout->pluginId], false) }}" integrity="{{ $script->integrity }}" defer></script>
            <script src="/assets/checkout.js?v={{ (int) filemtime(public_path('assets/checkout.js')) }}" defer></script>
        </x-slot:scripts>
    @endif
    <x-page-header :title="\App\Http\Controllers\Checkout\ShowCheckout::TITLE" :back="$kept->backTo" :back-label="$kept->backLabel" />
    @php($refused = $faults->refusalFor(\App\Http\Controllers\Checkout\ShowCheckout::FORM))
    @if ($refused !== null)
        <x-refusal :refusal="$refused" />
        @php($next = $forPurchase ? CheckoutWords::purchaseNext($refused->knownCode()) : null)
        @if ($next !== null)
            <div class="mb-3" data-testid="checkoutPurchaseNext">
                <p>{{ $next }}</p>
                @if ($refused->knownCode() === \App\ApiClient\RefusalCode::AccountExists)
                    <a class="btn btn-primary" href="{{ route('signIn.start', [], false) }}" data-testid="checkoutSignIn">Sign in</a>
                @endif
                <a class="btn mh-btn--soft" href="{{ $kept->backTo }}" data-testid="checkoutPurchaseBack">{{ $kept->backLabel }}</a>
            </div>
        @endif
    @endif
    <x-card title="{{ $savesOnly ? 'Save a card' : 'What you pay' }}" id="checkoutTitle" testid="checkout" part="checkout" :data-mh-read-again="$state === CheckoutsState::Pending ? (string) $checkAgainSeconds : null" :data-mh-read-again-for="$state === CheckoutsState::Pending ? $kept->id : null">
        @if ($readRefusal !== null)
            <x-refusal :refusal="$readRefusal" />
        @else
            <dl class="row" data-testid="checkoutWhat">
                <dt class="col-5">For</dt>
                <dd class="col-7" data-testid="checkoutDescription">{{ $checkout->description }}</dd>
                @unless ($savesOnly)
                    <dt class="col-5">Amount</dt>
                    <dd class="col-7" data-testid="checkoutAmount">{{ MoneyAmount::shown($checkout->amount->amount, $checkout->amount->currency) }}</dd>
                @endunless
            </dl>
            @if ($checkout->savesMethod && ! $savesOnly)
                <p class="form-hint" data-testid="checkoutSaves">The card you enter is also saved, and later renewals are charged to it.</p>
            @endif

            @if ($state === CheckoutsState::Open)
                @if ($fields)
                    <form method="post" action="{{ route('checkout.completions', ['checkoutId' => $kept->id], false) }}" autocomplete="off" novalidate data-mh-checkout-form data-testid="checkoutForm" data-mh-page>
                        @csrf
                        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                        <input type="hidden" name="{{ \App\Http\Controllers\Checkout\CompleteCheckout::ENTRY_FIELD }}" value="" data-mh-checkout-entry>
                        <div class="mb-3" data-mh-checkout-fields data-mh-checkout-settings="{{ json_encode((object) $presentation->settings, JSON_THROW_ON_ERROR) }}" data-testid="checkoutFields">
                            <p class="text-secondary mb-0 d-none" data-mh-checkout-loading>The payment fields are loading.</p>
                        </div>
                        <noscript>
                            <div class="alert alert-warning" role="alert" data-testid="checkoutNoScript">
                                <p>The payment fields need JavaScript enabled in this browser. Nothing was charged. Enable JavaScript and try again, or go back.</p>
                                <a class="btn btn-primary" href="{{ $page }}">Try again</a>
                                <a class="btn mh-btn--soft" href="{{ $kept->backTo }}">{{ $kept->backLabel }}</a>
                            </div>
                        </noscript>
                        <div class="alert alert-warning d-none" role="alert" data-mh-checkout-stuck data-testid="checkoutStuck">
                            <p>The payment fields did not load. Nothing was charged. Try again, or go back.</p>
                            <a class="btn btn-primary" href="{{ $page }}" data-testid="checkoutStuckAgain">Try again</a>
                            <a class="btn mh-btn--soft" href="{{ $kept->backTo }}" data-testid="checkoutStuckBack">{{ $kept->backLabel }}</a>
                        </div>
                        <p class="text-danger d-none" role="alert" data-mh-checkout-problem data-testid="checkoutProblem"></p>
                        <button type="submit" class="btn btn-primary w-100 d-none" data-mh-checkout-pay data-testid="checkoutPay">{{ $savesOnly ? 'Save this card' : 'Pay '.MoneyAmount::shown($checkout->amount->amount, $checkout->amount->currency) }}</button>
                    </form>
                @elseif ($presentation?->type === PaymentPresentationType::Redirect && $presentation->address !== null)
                    @if ($turnedBack)
                        <p data-testid="checkoutTurnedBack">You came back without paying, so nothing was charged. You can go to the payment company's page again.</p>
                    @endif
                    <p>{{ $savesOnly ? 'You save your card on the payment company\'s own page, which brings you back here.' : 'You pay on the payment company\'s own page, which brings you back here.' }}</p>
                    <a class="btn btn-primary w-100" href="{{ $presentation->address }}" rel="noreferrer" data-testid="checkoutGoToCompany">Go to the payment company's page</a>
                @elseif ($scriptRefusal !== null)
                    <x-refusal :refusal="$scriptRefusal" />
                @else
                    <p class="mb-0" data-testid="checkoutCannotShow">This payment cannot be shown again here. Go back and start it again.</p>
                @endif
            @elseif ($state === CheckoutsState::Pending)
                <div data-testid="checkoutWaiting" role="status">
                    <p>{{ $savesOnly ? 'Your card is being saved. This page updates by itself in a moment.' : 'Your payment is being processed. This page updates by itself in a moment. Do not pay again.' }}</p>
                    <a class="btn mh-btn--soft w-100" href="{{ $page }}" data-testid="checkoutCheckAgain">Check again</a>
                </div>
            @elseif ($state === CheckoutsState::Succeeded)
                <div class="alert alert-success" role="status" data-testid="checkoutSucceeded">
                    {{ $savesOnly ? 'Your card is saved. Nothing was charged. Your renewals are charged to it from now on.' : 'Paid. Thank you. Your receipt is on your Billing page.' }}
                </div>
                <a class="btn btn-primary w-100" href="{{ $kept->backTo }}" data-testid="checkoutBack">{{ $kept->backLabel }}</a>
            @elseif ($state === CheckoutsState::Failed)
                <div class="alert alert-danger" role="alert" data-testid="checkoutFailed">{{ CheckoutWords::failed($checkout->failureReason) }}@if ($savesOnly) Nothing was saved.@endif</div>
                <form method="post" action="{{ route('checkout.retries', ['checkoutId' => $kept->id], false) }}" data-testid="checkoutRetryForm" data-mh-page>
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                    @if ($challenge !== null)
                        <x-challenge :challenge="$challenge" />
                    @endif
                    <button type="submit" class="btn btn-primary w-100" @if ($challenge !== null) disabled data-mh-challenge-pay @endif data-testid="checkoutRetry">Try again</button>
                </form>
            @elseif ($state === CheckoutsState::Expired)
                <div class="alert alert-danger" role="alert" data-testid="checkoutExpired">{{ $savesOnly ? 'This expired before your card was saved, and nothing was saved. Go back and start it again.' : 'This payment expired before it was finished, and nothing was charged. Go back and start it again.' }}</div>
                <a class="btn btn-primary w-100" href="{{ $kept->backTo }}" data-testid="checkoutBack">{{ $kept->backLabel }}</a>
            @else
                <div class="alert alert-danger" role="alert" data-testid="checkoutDropped">{{ CheckoutWords::NOT_TAKEN }}</div>
                <a class="btn btn-primary w-100" href="{{ $kept->backTo }}" data-testid="checkoutBack">{{ $kept->backLabel }}</a>
            @endif
        @endif
    </x-card>
</x-dynamic-component>
