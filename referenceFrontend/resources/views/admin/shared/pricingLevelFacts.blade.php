{{--
    A course's or an event's pricing levels, read only, as rows of a <dl class="row"> (docs/design.md EVT-43):
    where it offers one level, its member's price, its nonmember's price and its materials fee, each a row of
    its own; where it offers several, one row for each level, its name and its prices on one line
    (App\Http\Controllers\Admin\Courses\CourseWords::levelPrices()). A level retired is not shown. $levels
    are the levels as the API answered them.
--}}
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@php
    $shownLevels = CourseWords::offered($levels);
    $oneLevel = $shownLevels[0] ?? null;
@endphp
@if (count($shownLevels) <= 1)
    <dt class="col-7">A member's price</dt><dd class="col-5" data-testid="memberPrice">{{ CourseWords::price($oneLevel?->memberPrice) }}</dd>
    <dt class="col-7">A nonmember's price</dt><dd class="col-5" data-testid="nonmemberPrice">{{ CourseWords::price($oneLevel?->nonmemberPrice) }}</dd>
    <dt class="col-7">Materials fee</dt><dd class="col-5" data-testid="materialsFee">{{ CourseWords::fee($oneLevel?->materialsFee) }}</dd>
@else
    @foreach ($shownLevels as $shownLevel)
        <dt class="col-7" data-testid="pricingLevelName">{{ $shownLevel->name }}</dt>
        <dd class="col-5" data-testid="pricingLevelPrices">{{ CourseWords::levelPrices($shownLevel) }}@if ($shownLevel->description !== null)<br><span class="text-secondary small">{{ $shownLevel->description }}</span>@endif</dd>
    @endforeach
@endif
