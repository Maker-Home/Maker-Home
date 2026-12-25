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
    <x-modal-page operation="setGraceExtension" title="Extend grace" id="extendGrace" testid="extendGraceForm" save="Extend grace" method="put" :back="route('admin.recoveryCases.show', ['recoveryCaseId' => $case->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])"
                  :action="route('admin.recoveryCases.putGraceExtension', ['recoveryCaseId' => $case->id, ...\App\Support\Admin\Lists\OpenedFrom::kept(request())])" :refusal="$faults->refusalFor($form)"
                  :etag="$etag">
        <x-slot:line>The membership stays in grace through this day, or through the plan's grace where that runs later.</x-slot:line>
        @foreach (\App\Support\Admin\Lists\OpenedFrom::kept(request()) as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
        <x-field :form="$form" :faults="$faults" field="until" label="Until" type="date" width="short" :value="$case->graceExtension?->until ?? ''" required />
        <x-field :form="$form" :faults="$faults" field="reason" label="Reason" type="textarea" :value="$case->graceExtension?->reason ?? ''" required hint="For the admins. The member is not shown it." />
    </x-modal-page>
</x-layouts.admin>
