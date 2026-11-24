{{--
    The form of what a certification carries (App\Http\Controllers\Admin\Certifications\
    ShowCertificationPermissions, PRM-3, PRM-5, CERT-2), a form's own page (<x-modal-page>) that the
    certification's page opens in a modal: Within, where they reach, Everywhere, Its area or Its course, above
    the permissions component (<x-permissions>), a tick box form with Advanced. While the reach is its area or
    its course, a permission that can't be limited to that type is drawn disabled, "Can't be limited to an
    area", and All permissions always is: a certification can't carry it. The reach drawn is the one stored,
    or the one sent where the form comes back. What
    was typed comes back with a refusal, in the server's words, of the preview or of the save. Review sends
    it to the step that shows what the change would do before anything is saved. $certification is the
    certification as read, $grid the permissions, $idempotencyKey the key the save
    sends, so a second press sets it once, and $etag the certification's version tag the save sends back
    (App\Support\Admin\RecordTags).
--}}
@use('App\Support\Admin\CertificationPermissionsForm')
@use('App\Support\Admin\IdempotencyKeys')
@php
    $form = CertificationPermissionsForm::FORM;
    $sentBack = $faults->form === $form && old(CertificationPermissionsForm::WITHIN.'Drawn') !== null;
    $carried = $sentBack ? old(\App\Support\Admin\Roles\RoleForm::PERMISSIONS, []) : $certification->permissions;
    $carried = is_array($carried) ? array_values(array_filter($carried, is_string(...))) : [];
    $within = $certification->permissionsWithin instanceof \App\ApiClient\GivenWithin ? $certification->permissionsWithin->value : $certification->permissionsWithin;
    $within = $sentBack ? old(CertificationPermissionsForm::WITHIN, $within) : $within;
    $title = 'Edit permissions of '.$certification->name;
@endphp
<x-layouts.admin :title="$title">
    <x-slot:scripts>
        <script src="/assets/permissions.js?v={{ (int) filemtime(public_path('assets/permissions.js')) }}" defer></script>
    </x-slot:scripts>
    <x-modal-page :title="$title" id="certificationPermissions" testid="certificationPermissionsForm" save="Review the change" width="full"
                  :back="route('admin.certifications.show', ['certificationId' => $certification->id])"
                  :action="route('admin.certifications.permissions.review', ['certificationId' => $certification->id])"
                  :refusal="$faults->refusalFor($form)" :etag="$etag">
        <x-slot:line>Whoever holds {{ $certification->name }} while it counts can do what you set here. Only a system admin changes it.</x-slot:line>
        <div>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ CertificationPermissionsForm::WITHIN }}Drawn" value="1">
        <x-choices :name="CertificationPermissionsForm::WITHIN" id="certificationWithin" label="Within" :choices="['everywhere' => 'Everywhere', 'area' => 'Its area', 'course' => 'Its course']" :value="$within" class="mb-1" />
        <div class="form-hint mb-3">Its area is the area it is managed from. Its course is each course whose instructors hold it.</div>
        <x-admin.field-error :field="CertificationPermissionsForm::WITHIN" id="certificationWithinError" />
        <x-permissions :grid="$grid" id="certificationPermissionsGrid" :given="$carried" :limited-to="CertificationPermissionsForm::limitedTo($within)" :advanced="true" :name="\App\Support\Admin\Roles\RoleForm::PERMISSIONS" testid="certificationPermissionsGrid" class="mb-3" />
        <p class="form-hint mb-0">The next step shows what will change for the people who hold it. Nothing is saved until you save it there.</p>
        </div>
    </x-modal-page>
</x-layouts.admin>
