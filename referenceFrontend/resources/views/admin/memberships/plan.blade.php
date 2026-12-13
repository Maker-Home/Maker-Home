{{--
    A plan's page, which is its form (App\Http\Controllers\Admin\Memberships\ShowPlan, MEM-3, ACC-16, ADM-1,
    D317), and a new plan's page ($plan null, App\Http\Controllers\Admin\Memberships\ShowCreatePlan), drawn by
    this one view from the same field views in the same sections.

    Under its head (<x-record-head>, the part #planHead), which stays in view: the way back and stepping
    ($steps), the plan's name, Save, which sends the form, with Discard and "Unsaved changes", drawn disabled
    with $saveWhyOff where the person may not change a plan. The plan has no act of its own, so the head has no
    More beyond Discard on a narrow screen. The head links to the three sections: Details, Areas and Hours.
    The part #planDetails holds the form (#planForm, PATCH to admin.plans.change, acting in place and
    redrawing ShowPlan::DETAILS), with $etag, the plan's version tag as the page read it or the one it was
    sent with where it comes back refused, and the form's refusal, outside its sections. Details holds the
    plan's own fields (admin.memberships.planFields, drawn with the values the page was drawn with so only
    what was typed otherwise is sent) and, beside them as text, the way to the people on it in the list of
    people (D238, drawn disabled with the kit's sentence for a person who may not list people) and when it
    was last changed. Areas holds the areas the plan grants as a line of pills (admin.memberships.planAreasFields,
    $areaChoices), Hours its weekly hours (admin.memberships.planHoursFields). $open says which groups are
    open (App\Http\Controllers\Admin\Memberships\PlanScreen::drawn()): every field is drawn disabled with
    the kit's sentence where the person may not change a plan, and Areas where they may not list the areas;
    where the list of areas was refused or could not be read ($areasRefused), Areas alone is drawn closed
    with the refusal and the areas the plan grants, and the rest of the page draws.
    Save and Discard redraw the head and the form, which is drawn again from the plan as it stands. Every
    address of the page keeps the list it was opened from ($kept).

    A new plan's page has the head with Back alone to the plan list, Create where Save stands, and no More
    and no Discard; its form (#planForm) is sent as a page (data-mh-page) to admin.plans.store with the
    idempotency key ($idempotencyKey) that makes a second press make no second plan, and Create can be pressed
    from the start. Its fields start empty but for one person covered, and a refusal comes back with what was
    typed and the head marked as holding changes. Create leads to the new plan's page.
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
                        <x-card title="Details" id="planFieldsTitle" testid="planDetailsCard" :level="3">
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
