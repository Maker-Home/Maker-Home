{{--
    What a limited plan grants, under its price where a person chooses a plan (MEM-3, ACC-16): the join
    list (public.join.plans), the join plan page (public.join.plan) and the portal's Change plan
    (portal.membership.plans). $plan as the API answered it: "Areas:" with the areas it names, where it
    names any, and "Hours:" with its hours put short (App\Support\Admin\HoursWords::short()), where it has
    any. A plan with neither draws nothing. It works out nothing: it says what the server answered.
--}}
@use('App\Support\Admin\HoursWords')
@if ($plan->areas !== [])
    <p class="mb-1" data-testid="planAreas">Areas: {{ implode(', ', array_map(static fn (\App\ApiClient\AreaSummary $area): string => $area->name, $plan->areas)) }}</p>
@endif
@if ($plan->hours !== [])
    <p class="mb-1" data-testid="planHours">Hours: {{ HoursWords::short($plan->hours) }}</p>
@endif
