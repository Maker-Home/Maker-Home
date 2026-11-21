{{--
    The form of what a certification carries (App\Http\Controllers\Admin\Certifications\
    ShowCertificationPermissions, PRM-3, PRM-5, CERT-2), a form's own page (<x-modal-page>) that the
    certification's page opens in a modal: a level in each area and the extra permissions, the partial a
    role's form draws (admin.roles.levels), and where they reach, Everywhere, Its area or Its course. What
    was typed comes back with a refusal, in the server's words, of the preview or of the save. Review sends
    it to the step that shows what the change would do before anything is saved. $certification is the
    certification as read, $apart the catalogue's extra permissions, $idempotencyKey the key the save
    sends, so a second press sets it once, and $etag the certification's version tag the save sends back
    (App\Support\Admin\RecordTags).
--}}
@use('App\Support\Admin\CertificationPermissionsForm')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = CertificationPermissionsForm::FORM;
    $sentBack = $faults->form === $form && old(CertificationPermissionsForm::WITHIN.'Drawn') !== null;
    $carried = $sentBack ? old('permissionsApart', []) : $certification->permissionsApart;
    $carried = is_array($carried) ? $carried : [];
    $within = $certification->permissionsWithin instanceof \App\ApiClient\GivenWithin ? $certification->permissionsWithin->value : $certification->permissionsWithin;
    $within = $sentBack ? old(CertificationPermissionsForm::WITHIN, $within) : $within;
    $title = 'Edit permissions of '.$certification->name;
@endphp
<x-layouts.admin :title="$title" width="reading">
    <x-modal-page :title="$title" id="certificationPermissions" testid="certificationPermissionsForm" save="Review the change"
                  :back="route('admin.certifications.show', ['certificationId' => $certification->id])"
                  :action="route('admin.certifications.permissions.review', ['certificationId' => $certification->id])"
                  :refusal="$faults->refusalFor($form)" :etag="$etag">
        <x-slot:line>Whoever holds {{ $certification->name }} while it counts can do what you set here. Only a system admin changes it.</x-slot:line>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ CertificationPermissionsForm::WITHIN }}Drawn" value="1">
        @include('admin.roles.levels', [
            'levels' => $certification->levels,
            'carried' => $carried,
            'apart' => $apart,
            'hint' => 'No level gives these. Tick each one a holder should have.',
        ])
        <x-choices :name="CertificationPermissionsForm::WITHIN" id="certificationWithin" label="Within" :choices="['everywhere' => 'Everywhere', 'area' => 'Its area', 'course' => 'Its course']" :value="$within" class="mb-1" />
        <div class="form-hint mb-3">Its area is the area it is managed from. Its course is each course whose instructors hold it.</div>
        <x-admin.field-error :field="CertificationPermissionsForm::WITHIN" id="certificationWithinError" />
        <p class="form-hint mb-0">The next step shows what will change for the people who hold it. Nothing is saved until you save it there.</p>
    </x-modal-page>
</x-layouts.admin>
