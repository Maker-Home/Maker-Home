{{--
    Under the role's name in a list of holdings: what the holding is limited to (PRM-5), named from the records
    the page read. A holding with no limit has no line.
--}}
@php($limitLine = \App\Support\Admin\Roles\HoldingLimitWords::line($holding, $limits))
@if ($limitLine !== null)
    <div class="small text-secondary" data-testid="holdingLimit">{{ $limitLine }}</div>
@endif
