{{--
    The form that extends the grace of the membership a case of a failed payment is for
    (App\Http\Controllers\Admin\Money\Recovery\ShowExtendGrace, PAY-26): $case as read. It asks for the last
    day of grace and why, each filled from the extension that stands, where one does, and says what an
    extension does. It is a form's own page (<x-modal-page>), sent as PUT.
--}}
@use('App\Http\Controllers\Admin\Money\Recovery\ShowExtendGrace')
@php
    $form = ShowExtendGrace::FORM;
@endphp
<x-layouts.admin title="Extend grace" width="reading">
    <x-modal-page title="Extend grace" id="extendGrace" testid="extendGraceForm" save="Extend grace" method="put" :back="route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id])"
                  :action="route('admin.recoveryCases.putGraceExtension', ['recoveryCaseId' => $case->id])" :refusal="$faults->refusalFor($form)"
                  :etag="$etag">
        <x-slot:line>The membership stays in grace through this day, or through the plan's grace where that runs later.</x-slot:line>
        @include('admin.shared.field', ['form' => $form, 'field' => 'until', 'name' => 'until', 'label' => 'Until', 'type' => 'date', 'required' => true, 'value' => $case->graceExtension?->until ?? ''])
        @include('admin.shared.field', ['form' => $form, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'value' => $case->graceExtension?->reason ?? '', 'hint' => 'For the admins. The member is not shown it.'])
    </x-modal-page>
</x-layouts.admin>
