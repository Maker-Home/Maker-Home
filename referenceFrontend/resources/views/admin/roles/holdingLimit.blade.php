{{--
    Under the role's name in a list of holdings (PRM-5): what the holding is limited to, in the words of
    App\Support\Admin\Roles\HoldingLimitWords, named from $limits, the records the page read
    (App\Support\Admin\Roles\LimitChoices). A holding with no limit has no line. Included with $holding.
--}}
@php($limitLine = \App\Support\Admin\Roles\HoldingLimitWords::line($holding, $limits))
@if ($limitLine !== null)
    <div class="small text-secondary" data-testid="holdingLimit">{{ $limitLine }}</div>
@endif
