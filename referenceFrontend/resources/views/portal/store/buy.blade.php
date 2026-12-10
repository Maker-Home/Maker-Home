{{--
    Buying an item, or giving to a donation (App\Http\Controllers\Portal\Store\ShowBuyItem): $item at $price,
    which $priceWords says, with $chosen, the amount the giver chose where the price has none; $preview, what
    buying it now charges, the tax where it is more than nothing and, for a recurring price, for which days, or null with $previewRefused
    where the API refused it, with $shown, its total as the form carries it back; and $method, the member's saved card, or null, with $methodsRefused where the
    list was refused. Where the preview says it would be included with a plan, a role or a certification, one line says so and that
    nothing is charged, in place of the lines of the charge, and nothing about a card is drawn. With no unit free, or a refusal, the page says so in the server's words and offers no
    press. Otherwise one that charges nothing, or one with a saved card, has one press: Give for a
    donation, Buy for a price paid once, and for a recurring price words carrying what is charged; one with
    no saved card has Add card, with the ways to pay offered for saving one where there is more than one
    ($saveChoice, <x-feature::billing.pay-with>), which goes to the checkout page and comes back here. Each form sends $buyKey once, and the amount chosen; the press sends $shown, which the server charges or refuses, and its refusal draws this page again from a fresh preview. The refusal of a
    press is drawn at the top. Works with script off. Each form is a payment, or leads to one, so each is a
    page of its own (data-mh-page) and never acts in place.
--}}
@use('App\Http\Controllers\Portal\Payments\PaymentWords')
@use('App\Http\Controllers\Portal\Store\ShowBuyItem')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\IncludedWords')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Portal\StoreWords')
@php
    $noneFree = $preview !== null && $preview->freeUnits !== null && $preview->freeUnits <= 0;
    $pathOnly = ['itemId' => $route['itemId'], 'itemPriceId' => $route['itemPriceId']];
    $verb = $item->donation ? 'Give' : 'Buy';
    // What the card is charged: the total less the credit that comes off, as the server says (PAY-32).
    $pays = $preview !== null && $preview->charges && $preview->amountDue->amount > 0;
    $press = $item->donation || StoreWords::once($price->term) || ! $pays ? $verb : 'Buy and pay '.MembershipWords::money($preview->amountDue);
@endphp
<x-layouts.portal :title="$verb" width="reading">
    <x-page-header :title="$verb" :back="route('portal.store.item', ['itemId' => $item->id])" :back-label="$item->name" />
    @if ($faults->refusalFor(ShowBuyItem::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowBuyItem::FORM)" />
    @endif
    <x-card :title="$item->name" id="buyTitle" testid="buyItem">
        <p class="mb-2" data-testid="buyPrice">{{ $priceWords }}</p>
        @if ($previewRefused !== null)
            <x-refusal :refusal="$previewRefused" />
        @elseif ($noneFree)
            <p class="mb-0" data-testid="buyNoneFree">{{ StoreWords::NONE_FREE }}</p>
        @else
            @php($includedLine = $preview->includedWith !== null && ! $preview->charges ? IncludedWords::buyLine($preview->includedWith) : null)
            @if ($includedLine !== null)
                <p class="mb-3 fw-bold" data-testid="buyIncluded">{{ $includedLine }}</p>
            @else
                <dl class="row mb-3">
                    @if ($preview->startsOn !== null)
                        <dt class="col-7">For</dt>
                        <dd class="col-5 text-end" data-testid="buyDays">{{ MembershipWords::day($preview->startsOn) }} to {{ MembershipWords::day($preview->endsOn) }}</dd>
                    @endif
                    <dt class="col-7">Price</dt>
                    <dd class="col-5 text-end">{{ MembershipWords::money($preview->priceBeforeTax) }}</dd>
                    @if ($preview->tax->amount > 0)
                        <dt class="col-7">Tax</dt>
                        <dd class="col-5 text-end" data-testid="buyTax">{{ MembershipWords::money($preview->tax) }}</dd>
                    @endif
                    <dt class="col-7">Charged now</dt>
                    <dd class="col-5 text-end fw-bold" data-testid="buyTotal">{{ MembershipWords::money($preview->total) }}</dd>
                    @if ($preview->creditApplied->amount > 0)
                        <dt class="col-7">Credit</dt>
                        <dd class="col-5 text-end" data-testid="buyCredit">−{{ MembershipWords::money($preview->creditApplied) }}</dd>
                        <dt class="col-7">You pay</dt>
                        <dd class="col-5 text-end fw-bold" data-testid="buyDue">{{ MembershipWords::money($preview->amountDue) }}</dd>
                    @endif
                    @unless (StoreWords::once($price->term))
                        <dt class="col-7">After that</dt>
                        <dd class="col-5 text-end" data-testid="buyAfter">{{ $priceWords }}</dd>
                    @endunless
                </dl>
            @endif
            @if (! $pays || ($methodsRefused === null && $method !== null))
                <form method="post" action="{{ route('portal.store.buyIt', $pathOnly) }}" data-mh-page data-testid="buyForm">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $buyKey }}">
                    <input type="hidden" name="{{ ShowBuyItem::SHOWN }}" value="{{ $shown }}">
                    @if ($chosen !== null)
                        <input type="hidden" name="{{ ShowBuyItem::AMOUNT }}" value="{{ $chosen }}">
                    @endif
                    <x-button variant="primary" class="w-100">{{ $press }}</x-button>
                </form>
                @if ($pays)
                    <p class="text-secondary small mt-2 mb-0" data-testid="buyCard">Charged to your {{ PaymentWords::method($method->type, $method->brand, $method->lastFour) }}.</p>
                @endif
            @elseif ($methodsRefused !== null)
                <x-refusal :refusal="$methodsRefused" />
            @else
                <p data-testid="buyNoCard">You have no saved card. Save one, then come back here.</p>
                <form method="post" action="{{ route('portal.store.saveMethod', $pathOnly) }}" data-mh-page data-testid="buySaveCardForm">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $buyKey }}">
                    @if ($chosen !== null)
                        <input type="hidden" name="{{ ShowBuyItem::AMOUNT }}" value="{{ $chosen }}">
                    @endif
                    <x-feature::billing.pay-with :choice="$saveChoice" />
                    <x-button variant="primary" class="w-100">Add card</x-button>
                </form>
            @endif
        @endif
    </x-card>
</x-layouts.portal>
