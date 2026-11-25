{{--
    The Donate page (App\Http\Controllers\Public\Donations\ShowDonate), at the reading width: one form. For a
    visitor, "Your name" and "Email address", once for the page; a person signed in is not asked. Then the
    card Donations: each item's first picture beside its name and description, a button for each price
    with an amount set, which sends the item and the price; where the giver chooses, the amount, how often
    among the terms the item offers so, which sends that term's price, and Give, which sends the item. An
    item with a
    monthly price says when it is charged. With no donation offered it says so in one line and offers
    nothing. A refusal of the last press is at the top, in the server's words, with what was typed put back;
    where the address is on file (accountExists), it adds the way to sign in, which comes back here, and the
    way to the forgotten password page, as joining's page does.
    While public checkout asks a visitor a check, the form draws it (<x-challenge>) and every button that
    gives is disabled until it answers. Where more than one payment plugin is offered for what a gift
    pays, the top of the form draws the ways to pay ($payChoice, <x-pay-with>): one set for the gifts paid
    once and one for those that save the card, each only where such a price is shown, each saying which
    gifts it is for where both are drawn; a press restores the one chosen where it comes back refused. For
    each price it sends back which set pays it, so Give checks that set's choice before it opens the gift.
    Works with script off, but for the check.
--}}
@use('App\ApiClient\RefusalCode')
@use('App\Http\Controllers\Public\Donations\GiveDonation')
@use('App\Http\Controllers\Public\Donations\ShowDonate')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Portal\StoreWords')
@php
    $form = ShowDonate::FORM;
    $refusal = $faults->refusalFor($form);
    $pressed = $faults->form === $form ? old(GiveDonation::CHOSEN) : null;
@endphp
<x-layouts.public :title="ShowDonate::TITLE" width="reading" :site-name="$organizationName">
    <x-page-header :title="ShowDonate::TITLE" />
    @if ($refusal !== null)
        <x-refusal :refusal="$refusal" />
        @if ($refusal->knownCode() === RefusalCode::AccountExists)
            <div class="mb-3" data-testid="donateSignInWay">
                <p>Sign in with your password and you come back here to give as yourself. No password yet, or forgot it? Ask for a link to set one, sent to that address.</p>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-primary" href="{{ route('signIn.start', ['returnTo' => route('donate', [], false)], false) }}" data-testid="donateSignIn">Sign in</a>
                    <a class="btn mh-btn--soft" href="{{ route('signIn.reset', [], false) }}" data-testid="donateForgotPassword">Forgot your password?</a>
                </div>
            </div>
        @endif
    @endif
    @if ($itemsRefused !== null)
        <x-refusal :refusal="$itemsRefused" />
    @elseif ($donations === [])
        <p data-testid="donateNone">{{ ShowDonate::NONE }}</p>
    @else
        <form method="post" action="{{ route('donate.give', [], false) }}" novalidate autocomplete="off" data-testid="donateForm" data-mh-page>
            @csrf
            <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
            <x-pay-with :choice="$payChoice" />
            @foreach ($donations as $entry)
                @foreach ($entry->prices as $price)
                    @if (ShowDonate::setOf($price) !== null)
                        <input type="hidden" name="{{ GiveDonation::PLUGIN_SET }}[{{ $price->id }}]" value="{{ ShowDonate::setOf($price) }}">
                    @endif
                @endforeach
            @endforeach
            @unless ($signedIn)
                <x-card title="Your details" id="donateDetailsTitle" testid="donateDetails">
                    @include('portal.shared.field', ['field' => 'name', 'name' => 'name', 'label' => 'Your name', 'autocomplete' => 'name'])
                    @include('portal.shared.field', ['field' => 'email', 'name' => 'email', 'label' => 'Email address', 'type' => 'email', 'autocomplete' => 'email'])
                </x-card>
            @endunless
            @if ($challenge !== null)
                <x-challenge :challenge="$challenge" />
            @endif
            <x-card title="Donations" id="donationsTitle" testid="donateDonations">
                <ul class="list-unstyled mb-0">
                    @foreach ($donations as $entry)
                        @php
                            $chosenPrices = ShowDonate::chosenPrices($entry);
                            $amountId = 'amount-'.$entry->id;
                            $amountFault = $pressed === $entry->id ? $faults->fieldFor($form, GiveDonation::AMOUNT) : null;
                            $typed = $pressed === $entry->id ? old(GiveDonation::AMOUNT.'.'.$entry->id) : null;
                            $priceTyped = $faults->form === $form ? old(GiveDonation::CHOSEN_PRICE.'.'.$entry->id) : null;
                        @endphp
                        <li @class(['mb-4' => ! $loop->last]) data-testid="donateEntry">
                            <div class="mh-donate-head">
                                @php($picture = StoreWords::firstPicture($entry))
                                @if ($picture !== null)
                                    <img class="mh-donate-head__picture" src="{{ route('store.picture', ['itemId' => $entry->id, 'itemPictureId' => $picture->id]) }}" width="{{ $picture->width }}" height="{{ $picture->height }}" alt="" @if (! $loop->first) loading="lazy" @endif data-testid="donatePicture">
                                @endif
                                <div>
                                    <h3 class="h4 mb-1">{{ $entry->name }}</h3>
                                    @if ($entry->description !== null && $entry->description !== '')
                                        <p class="mb-2" data-testid="donateDescription">{{ $entry->description }}</p>
                                    @endif
                                </div>
                            </div>
                            @if (StoreWords::setPrices($entry) !== [])
                                <div class="d-flex flex-wrap gap-2">
                                    @foreach (StoreWords::setPrices($entry) as $price)
                                        <button type="submit" class="btn btn-outline-primary" @if ($challenge !== null) disabled data-mh-challenge-pay @endif name="{{ GiveDonation::PRICE }}" value="{{ $entry->id }}:{{ $price->id }}" data-testid="donateGive">{{ StoreWords::button($entry, $price) }}</button>
                                    @endforeach
                                </div>
                            @endif
                            @if ($chosenPrices !== [])
                                <div class="mt-2" data-testid="donateChosen">
                                    <div class="mb-2">
                                        <label class="form-label" for="{{ $amountId }}">Amount</label>
                                        <input @class(['form-control', 'is-invalid' => $amountFault !== null]) type="text" inputmode="decimal" id="{{ $amountId }}" name="{{ GiveDonation::AMOUNT }}[{{ $entry->id }}]"
                                               value="{{ is_string($typed) ? $typed : '' }}" autocomplete="off"
                                               @if ($amountFault !== null) aria-invalid="true" aria-describedby="{{ $amountId }}-error" @endif>
                                        @if ($amountFault !== null)
                                            <div class="invalid-feedback" id="{{ $amountId }}-error">{{ $amountFault }}</div>
                                        @endif
                                    </div>
                                    @if (count($chosenPrices) > 1)
                                        <x-choices class="mb-2" :name="GiveDonation::CHOSEN_PRICE.'['.$entry->id.']'" :id="'term-'.$entry->id" label="How often" :choices="$chosenPrices"
                                                   :value="is_string($priceTyped) && isset($chosenPrices[$priceTyped]) ? $priceTyped : array_key_first($chosenPrices)" />
                                    @else
                                        <input type="hidden" name="{{ GiveDonation::CHOSEN_PRICE }}[{{ $entry->id }}]" value="{{ array_key_first($chosenPrices) }}">
                                    @endif
                                    <button type="submit" class="btn btn-primary" @if ($challenge !== null) disabled data-mh-challenge-pay @endif name="{{ GiveDonation::CHOSEN }}" value="{{ $entry->id }}" data-testid="donateGiveChosen">Give</button>
                                </div>
                            @endif
                            @if (ShowDonate::offersMonthly($entry))
                                <p class="form-hint mt-2 mb-0" data-testid="donateMonthly">{{ ShowDonate::MONTHLY_LINE }} {{ ShowDonate::STOP_LINE }}</p>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-card>
        </form>
    @endif
</x-layouts.public>
