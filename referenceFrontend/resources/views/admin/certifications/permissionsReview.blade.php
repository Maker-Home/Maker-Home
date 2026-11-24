{{--
    The step before what a certification carries is saved (App\Http\Controllers\Admin\Certifications\
    ReviewCertificationPermissions, PRM-7, CERT-2), a form's own page (<x-modal-page>), so the modal the
    form was opened in shows it: "{n} people hold this now", then what they would gain and lose from the
    server's preview ($preview), by area, row and single permission in the catalogue's words from $grid
    (admin.roles.permissionsChange); then, where the reach is an area or a course, what was ticked and is not
    kept since that reach can't carry it ($sent->dropped); then what it would carry after saving, by area. Its
    one form sends the set as it was typed, less what was not kept ($sent), with the key the form drew ($idempotencyKey) and the certification's version tag
    the form was drawn with ($etag, App\Support\Admin\RecordTags), and may ask the person to
    confirm it is them.
--}}
@use('App\Support\Admin\CertificationPermissionsForm')
@use('App\Support\Admin\IdempotencyKeys')
@use('App\Support\Admin\Roles\PowerWords')
@php
    $holders = $preview->holdersNow === 1 ? '1 person holds this now' : $preview->holdersNow.' people hold this now';
    $title = 'Save the permissions of '.$certification->name.'?';
@endphp
<x-layouts.admin :title="$title">
    <x-modal-page :title="$title" id="certificationPermissionsReview" testid="certificationPermissionsReview" save="Save permissions" method="put"
                  :back="route('admin.certifications.show', ['certificationId' => $certification->id])"
                  :action="route('admin.certifications.permissions.save', ['certificationId' => $certification->id])" :etag="$etag">
        <x-slot:line>Nothing is saved yet. Check the change, then save.</x-slot:line>
        <div data-testid="certificationPermissionsPreview">
            <p data-testid="previewHolders">{{ $holders }}.</p>
            @include('admin.roles.permissionsChange', ['grid' => $grid, 'gained' => $preview->gained, 'lost' => $preview->lost])
        </div>
        @if ($sent->dropped !== [])
            <div class="alert alert-warning" data-testid="certificationPermissionsDropped">
                <p class="mb-1">Not kept, since they can't be limited to {{ $sent->within === \App\ApiClient\GivenWithin::Course ? 'a course' : 'an area' }}:</p>
                <ul class="mb-0">
                    @foreach ($sent->dropped as $key)
                        @if ($grid->permission($key) !== null)
                            <li>{{ $grid->permission($key)->words }}</li>
                        @endif
                    @endforeach
                </ul>
            </div>
        @endif
        <h3 class="h4">After saving</h3>
        <p data-testid="certificationPermissionsAfter">{{ PowerWords::certification($grid, $sent->permissions, $sent->within) }}</p>
        <input type="hidden" name="{{ IdempotencyKeys::FIELD }}" value="{{ $idempotencyKey }}">
        <input type="hidden" name="{{ CertificationPermissionsForm::WITHIN }}Drawn" value="1">
        @foreach ($sent->permissions as $permission)
            <input type="hidden" name="{{ \App\Support\Admin\Roles\RoleForm::PERMISSIONS }}[]" value="{{ $permission }}">
        @endforeach
        <input type="hidden" name="{{ CertificationPermissionsForm::WITHIN }}" value="{{ $sent->within->value }}">
        <p class="form-hint mb-0">You may be asked to confirm it is you.</p>
    </x-modal-page>
</x-layouts.admin>
