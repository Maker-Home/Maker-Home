{{--
    The form that revokes a person's certification (App\Http\Controllers\Admin\Certifications\
    ShowRevokeCertification, CERT-9): $holding names who holds what; the reason, which is plain text wherever
    it is shown. Access to what it gates stops at once. $fromCertification says it was opened from the
    certification's page, which it goes back to and Cancel leads to; otherwise both lead to the person's Access tab. It carries the holding's version tag as it was read
    (App\Support\Admin\RecordTags). It is a form's own page (<x-modal-page>): those pages open it in a modal.
--}}
@use('App\Http\Controllers\Admin\Certifications\RevokeCertification')
@use('App\Http\Controllers\Admin\Certifications\ShowRevokeCertification')
<x-layouts.admin :title="ShowRevokeCertification::TITLE" width="reading">
    <x-modal-page :title="'Revoke '.$holding->certification->name" id="revokeCertification" testid="revokeCertificationForm" save="Revoke it" method="put"
                  :back="$fromCertification ? route('admin.certifications.show', ['certificationId' => $holding->certification->id]) : route('admin.people.access', ['personId' => $holding->person->id])"
                  :action="route('admin.certificationHoldings.revocation', ['certificationHoldingId' => $holding->id])"
                  :refusal="$faults->refusalFor(RevokeCertification::FORM)" :etag="\App\Support\Admin\RecordTags::forForm(request(), RevokeCertification::FORM, $holding->etag)">
        <x-slot:line>From {{ $holding->person->name }}. It stops opening anything at once. A later grant starts it again from the beginning.</x-slot:line>
        @if ($fromCertification)
            <input type="hidden" name="{{ RevokeCertification::FROM_CERTIFICATION }}" value="1">
        @endif
        @include('admin.shared.field', ['form' => RevokeCertification::FORM, 'field' => 'reason', 'name' => 'reason', 'label' => 'Reason', 'type' => 'textarea', 'required' => true, 'hint' => 'Such as Ran the router without its dust collection.'])
    </x-modal-page>
</x-layouts.admin>
