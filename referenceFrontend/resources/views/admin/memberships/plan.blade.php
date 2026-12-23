{{--
    A plan's page, which is its form in the sections Details, Areas and Hours, and a new plan's page with Create
    where Save stands, drawn by this one view (MEM-3, ACC-16, ADM-1). $plan is the plan as read, or null
    for a new one; $steps the way back and the stepping; $saveWhyOff why Save or Create is drawn disabled; $etag
    the plan's version tag as read, or the one it was sent with where it comes back refused; $areaChoices the
    areas the plan may grant, drawn as pills; $open which groups are open, every field drawn disabled with the
    kit's sentence where the person may not change a plan, and Areas where they may not list the areas;
    $areasRefused the refusal of the areas' read, when Areas alone is drawn closed with the refusal and the
    plan's areas, and the rest of the page draws; $idempotencyKey the key a new plan's form sends, so a second
    press makes no second plan; $kept the list it was opened from, which every address of the page keeps. The
    plan has no act of its own, so the head has no More beyond Discard on a narrow screen; the fields are sent
    as drawn, so only what was typed otherwise goes; Save and Discard redraw the head and the form from the plan
    as it stands; a new plan's Create can be pressed from the start, its fields start empty but for one person
    covered, and a refusal comes back with what was typed and the head marked as holding changes.
--}}
@use('App\Http\Controllers\Admin\Memberships\CreatePlan')
@use('App\Http\Controllers\Admin\Memberships\ShowPlan')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Kit\NoPermission')
@php
    $form = CreatePlan::FORM;
    $new = $plan === null;
    $refusal = $faults->refusalFor($form);
    $title = $new ? 'New plan' : $plan->name;
    $sections = ['planDetailsSection' => 'Details', 'planAreasSection' => 'Areas', 'planHoursSection' => 'Hours'];
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
        <script src="/assets/pillsField.js?v={{ (int) filemtime(public_path('assets/pillsField.js')) }}" defer></script>
    </x-slot:scripts>
    @if ($new)
        <x-record-head :title="$title" :steps="$steps" :form="ShowPlan::FORM_ID" save="Create" :save-why-off="$saveWhyOff" part="planHead" :sections="$sections" :changed="$faults->form === $form" />
    @else
        <x-record-head :title="$title" :steps="$steps" :form="ShowPlan::FORM_ID" :save-why-off="$saveWhyOff" part="planHead" :sections="$sections"
                       :discard="route('admin.plans.show', ['planId' => $plan->id, ...$kept])" :redraw="ShowPlan::DETAILS" :changed="$faults->form === $form" />
    @endif
    <div class="mh-record">
        <div id="planDetails" data-mh-part>
            <form id="{{ ShowPlan::FORM_ID }}" class="mh-record__form" method="post" data-testid="planForm"
                  @if ($new) action="{{ route('admin.plans.store') }}" data-mh-page @else action="{{ route('admin.plans.change', ['planId' => $plan->id, ...$kept]) }}" data-mh-target="{{ \App\Http\Controllers\Admin\Memberships\ShowPlan::DETAILS }}" @endif>
                @csrf
                @if ($new)
                    <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
                @else
                    @method('PATCH')
                    <x-record-tag :etag="$etag" />
                @endif
                @if ($refusal !== null)
                    <div class="mh-record__refusal" data-testid="planRefused"><x-refusal :refusal="$refusal" /></div>
                @endif
                @if (! $open['plan'])
                    <div class="form-hint mb-3" data-testid="planNoPermission">{{ NoPermission::WORDS }}</div>
                @endif
                <fieldset @disabled(! $open['plan']) class="mh-record__fields" data-testid="planFields">
                    <x-record-section id="planDetailsSection" title="Details" testid="sectionDetails">
                        <x-card title="Details" id="planFieldsTitle" testid="planDetailsCard" :level="2">
                            @include('admin.memberships.planFields', ['form' => $form, 'drawn' => ! $new])
                        </x-card>
                        @unless ($new)
                            <x-slot:side>
                                <x-card title="Members" id="planMembersTitle" testid="planMembers" :level="3">
                                    <p class="text-secondary">The people on this plan are found in the list of people.</p>
                                    <x-button :href="route('admin.people.index', ['planId' => $plan->id])" testid="planMemberships" operation="listPeople">People on this plan</x-button>
                                    <p class="text-secondary mb-0 mt-3" data-testid="planUpdated">Last changed <x-moment :at="$plan->updatedAt" />.</p>
                                </x-card>
                            </x-slot:side>
                        @endunless
                    </x-record-section>
                    <x-record-section id="planAreasSection" title="Areas" card testid="sectionAreas">
                        @include('admin.memberships.planAreasFields', ['form' => $form, 'choices' => $areaChoices, 'refused' => $areasRefused, 'whyOff' => $areasRefused !== null ? \App\Http\Controllers\Admin\Memberships\PlanScreen::AREAS_UNREAD : ($open['areas'] ? null : NoPermission::WORDS)])
                    </x-record-section>
                    <x-record-section id="planHoursSection" title="Hours" card testid="sectionHours">
                        @include('admin.memberships.planHoursFields', ['form' => $form, 'whyOff' => null])
                    </x-record-section>
                </fieldset>
            </form>
        </div>
    </div>
</x-layouts.admin>
