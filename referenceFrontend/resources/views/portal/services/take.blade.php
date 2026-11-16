{{--
    Taking a service (App\Http\Controllers\Portal\Services\ShowTakeService): $service and its $term; $preview,
    what taking it now would charge, for which days and how many units are free, or null with $previewRefused
    where the API refused it; and $method, the member's saved card, or null, with $methodsRefused where the
    list was refused. With no unit free, or a refusal, the page says so in the server's words and offers no
    press. Otherwise one priced at nothing, or one with a saved card, has one press that takes it, its words
    carrying the amount; one with no saved card has Save a card, which goes to the checkout page and comes back
    here. Each form sends $takeKey once. The refusal of a press is drawn at the top. Works with script off.
--}}
@use('App\Http\Controllers\Portal\Payments\PaymentWords')
@use('App\Http\Controllers\Portal\Services\ShowTakeService')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\MembershipWords')
@use('App\Support\Admin\ServiceWords')
@php
    $noneFree = $preview !== null && $preview->freeUnits !== null && $preview->freeUnits <= 0;
    $route = ['serviceId' => $service->id, 'serviceTermId' => $term->id];
@endphp
<x-layouts.portal :title="ShowTakeService::TITLE" width="reading">
    <x-page-header :title="ShowTakeService::TITLE" :back="route('portal.services')" back-label="Services" />
    @if ($faults->refusalFor(ShowTakeService::FORM) !== null)
        <x-refusal :refusal="$faults->refusalFor(ShowTakeService::FORM)" />
    @endif
    <x-card :title="$service->name" id="takeTitle" testid="takeService">
        <p class="mb-2" data-testid="takePrice">{{ MembershipWords::price($term->price, $term->term) }}</p>
        @if ($previewRefused !== null)
            <x-refusal :refusal="$previewRefused" />
        @elseif ($noneFree)
            <p class="mb-0" data-testid="takeNoneFree">{{ ServiceWords::NONE_FREE }}</p>
        @else
            <dl class="row mb-3">
                <dt class="col-7">For</dt>
                <dd class="col-5 text-end" data-testid="takeDays">{{ MembershipWords::day($preview->startsOn) }} to {{ MembershipWords::day($preview->endsOn) }}</dd>
                <dt class="col-7">Price</dt>
                <dd class="col-5 text-end">{{ MembershipWords::money($preview->priceBeforeTax) }}</dd>
                <dt class="col-7">Tax</dt>
                <dd class="col-5 text-end">{{ MembershipWords::money($preview->tax) }}</dd>
                <dt class="col-7">Charged now</dt>
                <dd class="col-5 text-end fw-bold" data-testid="takeTotal">{{ MembershipWords::money($preview->total) }}</dd>
            </dl>
            <p class="text-secondary" data-testid="takeAfter">After that it is charged {{ MembershipWords::price($term->price, $term->term) }}, on the day your membership is charged.@if ($preview->freeUnits !== null) A free unit is yours as soon as you take it.@endif</p>
            @if (! $preview->charges)
                <form method="post" action="{{ route('portal.services.takeIt', $route) }}" data-testid="takeForm">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $takeKey }}">
                    <button type="submit" class="btn btn-primary w-100">Take it</button>
                </form>
            @elseif ($methodsRefused !== null)
                <x-refusal :refusal="$methodsRefused" />
            @elseif ($method !== null)
                <form method="post" action="{{ route('portal.services.takeIt', $route) }}" data-testid="takeForm">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $takeKey }}">
                    <button type="submit" class="btn btn-primary w-100">Take it and pay {{ MembershipWords::money($preview->total) }}</button>
                </form>
                <p class="text-secondary small mt-2 mb-0" data-testid="takeCard">Charged to your {{ PaymentWords::method($method->type, $method->brand, $method->lastFour) }}.</p>
            @else
                <p data-testid="takeNoCard">You have no saved card. Save one first, and you come back here to take it.</p>
                <form method="post" action="{{ route('portal.services.saveMethod', $route) }}" data-testid="takeSaveCardForm">
                    @csrf
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $takeKey }}">
                    <button type="submit" class="btn btn-primary w-100">Save a card</button>
                </form>
            @endif
        @endif
    </x-card>
</x-layouts.portal>
