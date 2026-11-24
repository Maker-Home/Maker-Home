{{--
    The Areas card of a plan's page (admin.memberships.plan, MEM-3, ACC-16): the areas a membership on the
    plan lets its people into, as the API answered them, each a link to the area's page where $mayOpenAreas
    says the person may read an area, or "Every area" where the plan names none. It has no press: the areas are
    set in the plan's Edit. The card is a part of the page (planAreas), which a save of the plan redraws
    (ShowPlan::PLAN).
--}}
@php
    $areaLinks = $mayOpenAreas;
@endphp
<section id="planAreas" data-mh-part class="card" aria-labelledby="planAreasTitle" data-testid="planAreas">
    <div class="card-header">
        <h2 class="card-title" id="planAreasTitle">Areas</h2>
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
