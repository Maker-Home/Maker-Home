{{--
    One priced line of a purchase, as list items, as the server priced it last (App\ApiClient\PricingQuoteLine):
    a line nothing changed is its words and what it costs. A line a rule changed, such as a discount code,
    is its words and its price before any rule, then under it each adjustment by its reason, a discount
    with a minus sign, then each of its taxes by name. Every amount is the server's, and nothing is added
    up here. $line is the line.
--}}
@use('App\Support\Admin\MoneyAmount')
@if ($line->adjustments === [])
    <li class="d-flex justify-content-between"><span>{{ $line->words }}</span><span>{{ MoneyAmount::shown($line->total->amount, $line->total->currency) }}</span></li>
@else
    <li class="d-flex justify-content-between"><span>{{ $line->words }}</span><span>{{ MoneyAmount::shown($line->listPrice->amount, $line->listPrice->currency) }}</span></li>
    @foreach ($line->adjustments as $adjustment)
        <li class="d-flex justify-content-between ps-3" data-testid="priceAdjustment"><span>{{ $adjustment->reason }}</span><span>{{ MoneyAmount::shown($adjustment->amount->amount, $adjustment->amount->currency) }}</span></li>
    @endforeach
    @foreach ($line->taxes as $tax)
        <li class="d-flex justify-content-between ps-3" data-testid="priceTax"><span>{{ $tax->name }}</span><span>{{ MoneyAmount::shown($tax->amount->amount, $tax->amount->currency) }}</span></li>
    @endforeach
@endif
