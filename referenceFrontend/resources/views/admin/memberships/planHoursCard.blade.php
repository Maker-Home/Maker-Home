{{--
    The Hours card of a plan's page (admin.memberships.plan, MEM-3, ACC-16): the weekly hours a membership
    on the plan lets its people in, as the API answered them, one row for each period in words
    (App\Support\Admin\HoursWords), or "Every hour" where the plan has none. It has no press: the hours are
    set in the plan's Edit. The card is a part of the page (planHours), which a save of the plan redraws
    (ShowPlan::PLAN).
--}}
@use('App\Support\Admin\HoursWords')
<section id="planHours" data-mh-part class="card" aria-labelledby="planHoursTitle" data-testid="planHours">
    <div class="card-header">
        <h2 class="card-title" id="planHoursTitle">Hours</h2>
    </div>
    <div class="card-body">
        @if ($plan->hours === [])
            <p class="mb-0" data-testid="everyHour">Every hour</p>
        @else
            <ul class="list-unstyled mb-0">
                @foreach ($plan->hours as $period)
                    <li data-testid="hoursPeriod">{{ HoursWords::period($period) }}</li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
