{{--
    The Hours card of a plan's page (admin.memberships.plan, MEM-3, ACC-16): the weekly hours a membership
    on the plan lets its people in, as the API answered them, one row for each period in words
    (App\Support\Admin\HoursWords), or "Every hour" where the plan has none. Edit hours in the head opens
    the form in a modal (admin.memberships.hoursForm), drawn disabled, with the kit's sentence, where the
    person may not manage plans ($mayManage). The card is a part of the page (planHours): the form's save
    redraws it in place, with the form of the plan, which carries the plan's version tag (ShowPlan::HOURS).
--}}
@use('App\Support\Admin\HoursWords')
<section id="planHours" data-mh-part class="card" aria-labelledby="planHoursTitle" data-testid="planHours">
    <div class="card-header">
        <h2 class="card-title" id="planHoursTitle">Hours</h2>
        <div class="card-actions">
            <x-permitted-action :when="$mayManage" label="Edit hours" testid="editPlanHours">
                <a class="btn btn-outline-primary" href="{{ route('admin.plans.hours.edit', ['planId' => $plan->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowPlan::HOURS }}" data-testid="editPlanHours">Edit hours</a>
            </x-permitted-action>
        </div>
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
