{{--
    The Areas card of a plan's page (admin.memberships.plan, MEM-3, ACC-16): the areas a membership on the
    plan lets its people into, as the API answered them, each a link to the area's page where $mayViewAreas
    says the person may see areas, or "Every area" where the plan names none. Edit areas in the head opens
    the form in a modal (admin.memberships.areasForm), drawn disabled, with the kit's sentence, where the
    person may not manage plans ($mayManage) or may not see areas ($mayViewAreas), whose list it offers. The
    card is a part of the page (planAreas): the form's save redraws it in place, with the form of the plan,
    which carries the plan's version tag (ShowPlan::AREAS).
--}}
@php
    $areaLinks = $mayViewAreas;
@endphp
<section id="planAreas" data-mh-part class="card" aria-labelledby="planAreasTitle" data-testid="planAreas">
    <div class="card-header">
        <h2 class="card-title" id="planAreasTitle">Areas</h2>
        <div class="card-actions">
            <x-permitted-action :when="$mayManage && $mayViewAreas" label="Edit areas" testid="editPlanAreas">
                <a class="btn btn-outline-primary" href="{{ route('admin.plans.areas.edit', ['planId' => $plan->id]) }}" data-mh-modal data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowPlan::AREAS }}" data-testid="editPlanAreas">Edit areas</a>
            </x-permitted-action>
        </div>
    </div>
    <div class="card-body">
        @if ($plan->areas === [])
            <p class="mb-0" data-testid="everyArea">Every area</p>
        @else
            <ul class="list-unstyled mb-0">
                @foreach ($plan->areas as $area)
                    <li data-testid="planAreaName">
                        @if ($areaLinks)
                            <a href="{{ route('admin.areas.show', ['placeId' => $area->id]) }}">{{ $area->name }}</a>
                        @else
                            {{ $area->name }}
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</section>
