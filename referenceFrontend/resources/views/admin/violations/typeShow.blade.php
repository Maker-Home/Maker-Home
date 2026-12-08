{{--
    One violation type's page, which is its form (App\Http\Controllers\Admin\Violations\ShowViolationType, VIO-1,
    D317), under its head (<x-record-head>, the part #violationTypeHead), which stays in view: Back alone to the
    types ($steps), the type's name with its status beside it, Offered or Retired, and Save, which sends the
    form, with Discard and "Unsaved changes", drawn disabled with $saveWhyOff where the person may not change
    types. It is one section, so the head draws no links. The part #violationTypeDetails holds the form
    (#violationTypeForm, PATCH to admin.violationTypes.change, acting in place and redrawing
    ShowViolationType::DETAILS), with $etag, the type's version tag as the page read it, or the one it was sent
    with where it comes back refused, and the form's refusal; its card holds the type's six fields
    (admin.violations.typeFields). A retired type's fields are drawn read-only: it is offered on no form, and
    nothing of it is changed again.
--}}
@use('App\Http\Controllers\Admin\Violations\ShowViolationType')
@php
    $form = ShowViolationType::FORM;
    $retired = $type->retiredAt !== null;
    $tone = $retired ? \App\Enums\Tone::Neutral : \App\Enums\Tone::Success;
@endphp
<x-layouts.admin :title="$type->name">
    <x-slot:scripts>
        <script src="/assets/formFits.js?v={{ (int) filemtime(public_path('assets/formFits.js')) }}" defer></script>
        <script src="/assets/recordHead.js?v={{ (int) filemtime(public_path('assets/recordHead.js')) }}" defer></script>
    </x-slot:scripts>
    <x-record-head :title="$type->name" :steps="$steps" part="violationTypeHead" :tone="$tone"
                   :form="$retired ? null : ShowViolationType::FORM_ID" :save-why-off="$saveWhyOff" :discard="route('admin.violationTypes.show', ['violationTypeId' => $type->id])"
                   :redraw="\App\Http\Controllers\Admin\Violations\ShowViolationType::DETAILS" :changed="$faults->form === $form">
        <x-slot:line>
            <x-status :tone="$tone" data-testid="violationTypeStatus">{{ $retired ? 'Retired' : 'Offered' }}</x-status>
        </x-slot:line>
    </x-record-head>
    <div class="mh-record">
        <div id="violationTypeDetails" data-mh-part>
            <form id="{{ ShowViolationType::FORM_ID }}" class="mh-record__form" method="post" action="{{ route('admin.violationTypes.change', ['violationTypeId' => $type->id]) }}"
                  data-mh-target="{{ \App\Http\Controllers\Admin\Violations\ShowViolationType::DETAILS }}" data-testid="violationTypeForm">
                @csrf
                @method('PATCH')
                <x-record-tag :etag="$etag" />
                @if ($faults->refusalFor($form) !== null)
                    <div class="mh-record__refusal" data-testid="violationTypeRefused"><x-refusal :refusal="$faults->refusalFor($form)" /></div>
                @endif
                <x-record-section id="violationTypeSection" title="Details" card testid="sectionDetails">
                    @if ($retired)
                        <p class="text-secondary" data-testid="retiredLine">It is retired: it is offered on no form, and the violations of it keep it.</p>
                        <fieldset disabled>
                            @include('admin.violations.typeFields', ['off' => false])
                        </fieldset>
                    @else
                        @include('admin.violations.typeFields', ['off' => $saveWhyOff !== null])
                    @endif
                </x-record-section>
            </form>
        </div>
    </div>
</x-layouts.admin>
